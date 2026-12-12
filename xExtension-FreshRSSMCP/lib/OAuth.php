<?php
declare(strict_types=1);

namespace FreshRSSMCP;

use Closure;
use RuntimeException;

final class OAuthError extends RuntimeException {
	public function __construct(public readonly string $error, string $description, public readonly int $httpStatus = 400) {
		parent::__construct($description);
	}
}

/** Public CIMD clients, personal bearer tokens, and one read-only FreshRSS resource. */
final class OAuth {
	public const CLIENT_ID = 'https://chatgpt.com/oauth/client.json';
	public const READ = 'freshrss.read';
	private const CODE_TTL = 300;
	private const ACCESS_TTL = 3600;
	private const GRANT_TTL = 90 * 86400;

	public function __construct(
		private readonly string $storageDir,
		private readonly string $issuer,
		private readonly string $resource,
		private readonly ?Closure $fetchClientDocument = null,
	) {}

	public function metadata(string $authorizeUrl, string $tokenUrl, string $revokeUrl): array {
		return [
			'issuer' => $this->issuer,
			'authorization_endpoint' => $authorizeUrl,
			'token_endpoint' => $tokenUrl,
			'revocation_endpoint' => $revokeUrl,
			'response_types_supported' => ['code'],
			'grant_types_supported' => ['authorization_code', 'refresh_token'],
			'code_challenge_methods_supported' => ['S256'],
			'scopes_supported' => [self::READ, 'offline_access'],
			'token_endpoint_auth_methods_supported' => ['none'],
			'revocation_endpoint_auth_methods_supported' => ['none'],
			'authorization_response_iss_parameter_supported' => true,
			'client_id_metadata_document_supported' => true,
		];
	}

	public function resourceMetadata(): array {
		return [
			'resource' => $this->resource,
			'authorization_servers' => [$this->issuer],
			'bearer_methods_supported' => ['header'],
			'scopes_supported' => [self::READ],
		];
	}

	/** The return value is suitable for a server-side consent session; never trust a posted username. */
	public function validateAuthorization(array $query): array {
		$redirect = $this->clientRedirect($query);
		if (self::field($query, 'response_type') !== 'code') {
			throw new OAuthError('unsupported_response_type', 'Use the authorization code flow.');
		}
		$this->requireResource($query);
		$challenge = self::field($query, 'code_challenge');
		if (self::field($query, 'code_challenge_method') !== 'S256' || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $challenge)) {
			throw new OAuthError('invalid_request', 'An S256 PKCE challenge is required.');
		}
		$request = [
			'response_type' => 'code', 'client_id' => self::field($query, 'client_id'), 'redirect_uri' => $redirect,
			'resource' => $this->resource, 'scope' => self::scope($query),
			'code_challenge' => $challenge, 'code_challenge_method' => 'S256',
		];
		if (array_key_exists('state', $query)) {
			$request['state'] = self::field($query, 'state');
		}
		return $request;
	}

	public function approve(array $validated, string $freshRssUser): string {
		$request = $this->validateAuthorization($validated);
		if ($freshRssUser === '' || $freshRssUser === '_') {
			throw new OAuthError('access_denied', 'A signed-in FreshRSS account is required.', 403);
		}
		$code = self::randomToken();
		$this->state(true, function (array &$db) use ($request, $code, $freshRssUser): void {
			$subject = $this->accountSubject($freshRssUser, true);
			if ($subject === null) {
				throw new OAuthError('access_denied', 'This FreshRSS account no longer exists.', 403);
			}
			$db['codes'][self::digest($code)] = [
				'user' => $freshRssUser, 'subject' => $subject, 'client_id' => $request['client_id'],
				'redirect' => $request['redirect_uri'],
				'challenge' => $request['code_challenge'], 'scope' => $request['scope'],
				'resource' => $this->resource, 'issuer' => $this->issuer,
				'expires' => time() + self::CODE_TTL, 'grant' => null,
			];
		});
		return $this->redirect($request, ['code' => $code]);
	}

	public function deny(array $validated): string {
		return $this->redirect($this->validateAuthorization($validated), ['error' => 'access_denied']);
	}

	/** No redirect at all until the client's identity and redirect URI have both been checked. */
	public function errorRedirect(array $query, OAuthError $error): ?string {
		try {
			$this->clientRedirect($query);
			if (array_key_exists('state', $query)) {
				self::field($query, 'state');
			}
		} catch (OAuthError) {
			return null;
		}
		return $this->redirect($query, ['error' => $error->error]);
	}

	private function redirect(array $request, array $parameters): string {
		$parameters['iss'] = $this->issuer;
		if (isset($request['state'])) {
			$parameters['state'] = $request['state'];
		}
		$uri = $request['redirect_uri'];
		return $uri . (str_contains($uri, '?') ? '&' : '?') . http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
	}

	public function token(array $post): array {
		$this->requirePublicClient($post);
		return match (self::field($post, 'grant_type')) {
			'authorization_code' => $this->exchange($post),
			'refresh_token' => $this->refresh($post),
			default => throw new OAuthError('unsupported_grant_type', 'Unsupported grant type.'),
		};
	}

	private function exchange(array $post): array {
		$this->requireResource($post);
		$clientId = self::field($post, 'client_id');
		$codeHash = self::digest(self::field($post, 'code'));
		$redirect = self::field($post, 'redirect_uri');
		$verifier = self::field($post, 'code_verifier');
		if (!preg_match('/^[A-Za-z0-9._~-]{43,128}$/D', $verifier)) {
			throw self::invalidGrant();
		}
		$challenge = self::base64Url(hash('sha256', $verifier, true));
		$result = $this->state(true, function (array &$db) use ($codeHash, $redirect, $challenge, $clientId) {
			$code = $db['codes'][$codeHash] ?? null;
			// Grants issued before multiple clients were accepted belong to the ChatGPT client.
			if (!$code || !$this->activeAccount($code) || $code['redirect'] !== $redirect || !hash_equals($code['challenge'], $challenge)
				|| ($code['client_id'] ?? self::CLIENT_ID) !== $clientId) {
				return self::invalidGrant();
			}
			if ($code['grant'] !== null) {
				unset($db['grants'][$code['grant']]);
				return self::invalidGrant();
			}
			$family = self::randomToken();
			$offline = in_array('offline_access', explode(' ', $code['scope']), true);
			$db['codes'][$codeHash]['grant'] = $family;
			$db['grants'][$family] = [
				'user' => $code['user'], 'subject' => $code['subject'], 'client_id' => $clientId,
				'scope' => $code['scope'], 'issuer' => $this->issuer, 'resource' => $this->resource,
				'expires' => time() + ($offline ? self::GRANT_TTL : self::ACCESS_TTL),
			];
			return $this->issueTokens($db, $family, $code['scope'], $offline);
		});
		if ($result instanceof OAuthError) {
			throw $result;
		}
		return $result;
	}

	private function refresh(array $post): array {
		if (array_key_exists('resource', $post)) {
			$this->requireResource($post);
		}
		$hash = self::digest(self::field($post, 'refresh_token'));
		$clientId = self::field($post, 'client_id');
		$scope = array_key_exists('scope', $post) ? self::scope($post) : null;
		$result = $this->state(true, function (array &$db) use ($hash, $scope, $clientId) {
			$token = $db['refresh'][$hash] ?? null;
			$family = is_array($token) ? ($token['grant'] ?? null) : null;
			$grant = is_string($family) ? ($db['grants'][$family] ?? null) : null;
			if (!is_array($token) || !is_array($grant) || !$this->activeAccount($grant) || ($grant['client_id'] ?? self::CLIENT_ID) !== $clientId) {
				return self::invalidGrant();
			}
			if (($token['used'] ?? false) === true) {
				// A reused rotating refresh token invalidates every token in this grant.
				unset($db['grants'][$family]);
				return self::invalidGrant();
			}
			if ($scope !== null && array_diff(explode(' ', $scope), explode(' ', $grant['scope']))) {
				return new OAuthError('invalid_scope', 'A refresh cannot expand the approved scope.');
			}
			$db['refresh'][$hash]['used'] = true;
			// RFC 6749 section 6: a replacement refresh token keeps the original grant's scope.
			return $this->issueTokens($db, $family, $scope ?? $grant['scope'], issueRefresh: true);
		});
		if ($result instanceof OAuthError) {
			throw $result;
		}
		return $result;
	}

	private function issueTokens(array &$db, string $family, string $accessScope, bool $issueRefresh): array {
		$grant = $db['grants'][$family];
		$access = self::randomToken();
		$ttl = min(self::ACCESS_TTL, max(0, $grant['expires'] - time()));
		$db['access'][self::digest($access)] = ['grant' => $family, 'expires' => time() + $ttl, 'scope' => $accessScope];
		$result = ['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => $ttl, 'scope' => $accessScope];
		if ($issueRefresh) {
			$refresh = self::randomToken();
			$db['refresh'][self::digest($refresh)] = ['grant' => $family, 'used' => false];
			$result['refresh_token'] = $refresh;
		}
		return $result;
	}

	/** One long-lived read token for clients that send Authorization and do not run OAuth. Shown once by the caller. */
	public function issuePersonalToken(string $freshRssUser): string {
		if ($freshRssUser === '' || $freshRssUser === '_') {
			throw new OAuthError('access_denied', 'A signed-in FreshRSS account is required.', 403);
		}
		$token = 'frmcp_' . self::randomToken();
		$this->state(true, function (array &$db) use ($freshRssUser, $token): void {
			$subject = $this->accountSubject($freshRssUser, true);
			if ($subject === null) {
				throw new OAuthError('access_denied', 'This FreshRSS account no longer exists.', 403);
			}
			if (!isset($db['personal']) || !is_array($db['personal'])) {
				$db['personal'] = [];
			}
			foreach ($db['personal'] as $hash => $record) {
				if (is_array($record) && ($record['user'] ?? '') === $freshRssUser && ($record['resource'] ?? '') === $this->resource) {
					unset($db['personal'][$hash]);
				}
			}
			$db['personal'][self::digest($token)] = [
				'user' => $freshRssUser, 'subject' => $subject, 'scope' => self::READ,
				'resource' => $this->resource, 'issuer' => $this->issuer,
				'expires' => time() + self::GRANT_TTL,
			];
		});
		return $token;
	}

	public function userForToken(string $opaque): ?string {
		if (str_starts_with($opaque, 'frmcp_')) {
			if (!preg_match('/^frmcp_[A-Za-z0-9_-]{43}$/D', $opaque)) {
				return null;
			}
			return $this->state(false, function (array $db) use ($opaque): ?string {
				$record = $this->personalRecord($db, $opaque);
				if ($record === null || ($record['expires'] ?? 0) <= time() || !$this->activeAccount($record)
					|| !in_array(self::READ, explode(' ', (string)($record['scope'] ?? '')), true)) {
					return null;
				}
				return $record['user'];
			});
		}
		if (!preg_match('/^[A-Za-z0-9_-]{43}$/D', $opaque)) {
			return null;
		}
		return $this->state(false, function (array $db) use ($opaque): ?string {
			$access = $db['access'][self::digest($opaque)] ?? null;
			if (!is_array($access)) {
				return null;
			}
			$grant = $db['grants'][$access['grant'] ?? ''] ?? null;
			if (!is_array($grant) || $access['expires'] <= time() || $grant['expires'] <= time() || !$this->activeAccount($grant)
					|| !in_array(self::READ, explode(' ', $access['scope'] ?? $grant['scope']), true)) {
				return null;
			}
			return $grant['user'];
		});
	}

	public function revoke(array $post): void {
		$this->requirePublicClient($post);
		$token = self::field($post, 'token');
		$this->state(true, function (array &$db) use ($token): void {
			$hash = self::digest($token);
			$access = $db['access'][$hash] ?? null;
			$refresh = $db['refresh'][$hash] ?? null;
			$family = (is_array($access) ? ($access['grant'] ?? null) : null) ?? (is_array($refresh) ? ($refresh['grant'] ?? null) : null);
			if (is_string($family) && isset($db['grants'][$family]) && is_array($db['grants'][$family]) && $this->matchesSite($db['grants'][$family])) {
				unset($db['grants'][$family]);
			}
			$personal = $this->personalRecord($db, $token);
			if ($personal !== null && $this->matchesSite($personal)) {
				foreach ($db['personal'] as $key => $record) {
					if ($record === $personal) {
						unset($db['personal'][$key]);
					}
				}
			}
		});
	}

	public function revokeUser(string $freshRssUser): void {
		$this->state(true, static function (array &$db) use ($freshRssUser): void {
			foreach (['grants', 'codes', 'personal'] as $bucket) {
				if (!isset($db[$bucket]) || !is_array($db[$bucket])) {
					continue;
				}
				foreach ($db[$bucket] as $hash => $record) {
					if (is_array($record) && ($record['user'] ?? null) === $freshRssUser) {
						unset($db[$bucket][$hash]);
					}
				}
			}
		});
	}

	private function matchesSite(array $record): bool {
		return $record['resource'] === $this->resource && $record['issuer'] === $this->issuer;
	}

	private function activeAccount(array $record): bool {
		return $this->matchesSite($record) && isset($record['subject'])
			&& $record['subject'] === $this->accountSubject($record['user'], false);
	}

	/** FreshRSS removes this file with the account. A new user with the same name gets a different subject. */
	private function accountSubject(string $user, bool $create): ?string {
		if (!defined('USERS_PATH') || $user === '_' || $user === '' || basename($user) !== $user || $user[0] === '.') {
			return null;
		}
		$account = \USERS_PATH . '/' . $user;
		if (!is_file($account . '/config.php')) {
			return null;
		}
		$path = $account . '/freshrss-mcp-subject';
		if (is_file($path)) {
			$subject = file_get_contents($path);
			return is_string($subject) && preg_match('/^[A-Za-z0-9_-]{43}$/D', $subject) ? $subject : null;
		}
		if (!$create) {
			return null;
		}
		// The calling consent transaction holds the exclusive installation lock.
		$subject = self::randomToken();
		$temp = tempnam($account, '.mcp-');
		if (!is_string($temp)) {
			throw new RuntimeException('Cannot bind the grant to this FreshRSS account.');
		}
		try {
			if (!chmod($temp, 0600) || file_put_contents($temp, $subject) !== strlen($subject) || !rename($temp, $path)) {
				throw new RuntimeException('Cannot save the FreshRSS account binding.');
			}
		} finally {
			if (is_file($temp)) {
				unlink($temp);
			}
		}
		return $subject;
	}

	private function requireResource(array $params): void {
		if (($params['resource'] ?? null) !== $this->resource) {
			throw new OAuthError('invalid_target', 'The resource must exactly match this FreshRSS MCP URL.');
		}
	}

	private static function scope(array $params): string {
		$words = explode(' ', trim(self::field($params, 'scope', self::READ)));
		$scopes = array_unique(array_filter($words, static fn(string $word): bool => $word !== ''));
		if (!in_array(self::READ, $scopes, true) || array_diff($scopes, [self::READ, 'offline_access'])) {
			throw new OAuthError('invalid_scope', 'Request freshrss.read and optionally offline_access.');
		}
		return count($scopes) === 2 ? self::READ . ' offline_access' : self::READ;
	}

	private function requirePublicClient(array $params): void {
		if (isset($params['client_secret']) || isset($params['client_assertion']) || isset($params['client_assertion_type'])) {
			throw new OAuthError('invalid_client', 'This server only accepts a public PKCE client.');
		}
		$this->assertClientIdUrl(self::field($params, 'client_id'));
	}

	/** CIMD client_id: an https URL we can fetch without becoming an internal-network proxy. */
	private function assertClientIdUrl(string $url): void {
		if (strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f#\\\\]/', $url)) {
			throw new OAuthError('invalid_client', 'Client metadata must be an https URL.');
		}
		$parts = parse_url($url);
		$host = strtolower((string)($parts['host'] ?? ''));
		$path = (string)($parts['path'] ?? '');
		$port = $parts['port'] ?? 443;
		if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
			|| isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
			|| $port !== 443 || $path === '' || $path === '/'
			|| filter_var($host, FILTER_VALIDATE_IP)
			|| !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/D', $host)
			|| preg_match('/\.(?:local|localhost|internal|invalid|home|lan|localdomain)$/D', $host)) {
			throw new OAuthError('invalid_client', 'Client metadata must be an https URL on a public host.');
		}
	}

	public static function isPublicIp(string $ip): bool {
		$packed = @inet_pton($ip);
		if ($packed === false) {
			return false;
		}
		// Reject every IPv4-mapped form. filter_var treats ::ffff:10.0.0.1 as a public IPv6 address.
		if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
			return false;
		}
		if (strlen($packed) === 4) {
			$n = unpack('N', $packed);
			$addr = $n[1] ?? 0;
			// RFC 6598 shared address space is not globally routable.
			if ($addr >= 0x64400000 && $addr <= 0x647FFFFF) {
				return false;
			}
		}
		return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
	}

	private function clientRedirect(array $params): string {
		$this->requirePublicClient($params);
		$clientId = self::field($params, 'client_id');
		$redirect = self::field($params, 'redirect_uri');
		if (preg_match('/[\x00-\x20\x7f#\\\\]/', $redirect)) {
			throw new OAuthError('invalid_request', 'Redirect URI contains a forbidden character.');
		}
		$redirectParts = parse_url($redirect);
		if (is_array($redirectParts) && (isset($redirectParts['user']) || isset($redirectParts['pass']))) {
			throw new OAuthError('invalid_request', 'Redirect URI must not contain credentials.');
		}
		$client = $this->state(false, static function (array $db) use ($clientId): ?array {
			$cached = $db['clients'][$clientId] ?? null;
			if (is_array($cached)) {
				return $cached;
			}
			if ($clientId === self::CLIENT_ID && isset($db['client']['redirects']) && is_array($db['client'])) {
				return $db['client'];
			}
			return null;
		});
		if (!is_array($client) || ($client['expires'] ?? 0) <= time()) {
			$fetch = $this->fetchClientDocument;
			$document = $fetch ? $fetch($clientId) : $this->downloadClient($clientId);
			$methods = $document['token_endpoint_auth_methods_supported'] ?? [$document['token_endpoint_auth_method'] ?? ''];
			$redirects = $document['redirect_uris'] ?? null;
			if (($document['client_id'] ?? '') !== $clientId || !is_array($redirects) || !is_array($methods)
				|| !in_array('none', $methods, true)) {
				throw new OAuthError('invalid_client', 'Client metadata does not authorize this public-client flow.');
			}
			$allowed = [];
			foreach ($redirects as $uri) {
				if (!is_string($uri) || strlen($uri) > 2048 || preg_match('/[\x00-\x20\x7f#\\\\]/', $uri) || !$this->acceptableRedirect($uri)) {
					continue;
				}
				$allowed[] = $uri;
			}
			if ($allowed === []) {
				throw new OAuthError('invalid_client', 'Client metadata does not list a usable redirect URI.');
			}
			$client = ['redirects' => $allowed, 'expires' => time() + 300];
			$this->state(true, static function (array &$db) use ($clientId, $client): void {
				if (!isset($db['clients']) || !is_array($db['clients'])) {
					$db['clients'] = [];
				}
				$db['clients'][$clientId] = $client;
				if ($clientId === self::CLIENT_ID) {
					$db['client'] = $client;
				}
			});
		}
		if (!$this->redirectMatches($redirect, $client['redirects'])) {
			throw new OAuthError('invalid_request', 'Redirect URI does not match the published client metadata.');
		}
		return $redirect;
	}

	private function acceptableRedirect(string $uri): bool {
		$parts = parse_url($uri);
		if (!is_array($parts) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
			return false;
		}
		$scheme = strtolower((string)($parts['scheme'] ?? ''));
		$host = strtolower((string)($parts['host'] ?? ''));
		if ($host === '' || preg_match('/\.(?:local|localhost|internal|invalid|home|lan|localdomain|arpa)$/D', $host)) {
			return false;
		}
		// Native apps use http loopback. Do not send the code to https://127.0.0.1 or a private address.
		if (self::isLoopbackHost($host)) {
			return $scheme === 'http';
		}
		if (filter_var($host, FILTER_VALIDATE_IP)) {
			return $scheme === 'https' && self::isPublicIp($host);
		}
		return $scheme === 'https';
	}

	private function redirectMatches(string $redirect, array $allowed): bool {
		if (in_array($redirect, $allowed, true)) {
			return true;
		}
		$wanted = parse_url($redirect);
		if (!is_array($wanted) || !self::isLoopbackHost((string)($wanted['host'] ?? ''))) {
			return false;
		}
		foreach ($allowed as $candidate) {
			if (!is_string($candidate)) {
				continue;
			}
			$registered = parse_url($candidate);
			if (is_array($registered) && $this->sameLoopback($wanted, $registered)) {
				return true;
			}
		}
		return false;
	}

	/** RFC 8252 section 7.3: a native app's loopback port is chosen at runtime. */
	private function sameLoopback(array $wanted, array $registered): bool {
		if (strtolower((string)($wanted['scheme'] ?? '')) !== 'http' || strtolower((string)($registered['scheme'] ?? '')) !== 'http') {
			return false;
		}
		$wantedHost = strtolower((string)($wanted['host'] ?? ''));
		$registeredHost = strtolower((string)($registered['host'] ?? ''));
		if (!self::isLoopbackHost($wantedHost) || $wantedHost !== $registeredHost) {
			return false;
		}
		$path = static fn(array $parts): string => ($parts['path'] ?? '') === '' ? '/' : (string)$parts['path'];
		if ($path($wanted) !== $path($registered) || ($wanted['query'] ?? '') !== ($registered['query'] ?? '')) {
			return false;
		}
		foreach ([$wanted, $registered] as $parts) {
			if (isset($parts['user']) || isset($parts['pass'])) {
				return false;
			}
		}
		return true;
	}

	public static function isLoopbackHost(string $host): bool {
		$host = strtolower($host);
		return in_array($host, ['127.0.0.1', 'localhost', '::1', '[::1]'], true);
	}

	private function downloadClient(string $url): array {
		$this->assertClientIdUrl($url);
		$error = new OAuthError('temporarily_unavailable', 'Cannot load the client metadata document. Check outgoing HTTPS connectivity.', 503);
		$host = (string)parse_url($url, PHP_URL_HOST);
		$pinned = $this->pinPublicAddress($host);
		if (!function_exists('curl_init') || !($ch = curl_init($url))) {
			throw $error;
		}
		$body = '';
		$options = [
			CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 8,
			CURLOPT_HTTPHEADER => ['Accept: application/json'],
			CURLOPT_USERAGENT => 'FreshRSS-MCP/0.2 (OAuth client discovery)',
			CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_RESOLVE => [$host . ':443:' . $pinned],
			CURLOPT_WRITEFUNCTION => static function ($handle, string $bytes) use (&$body): int {
				if (strlen($body) + strlen($bytes) > 32768) {
					return 0;
				}
				$body .= $bytes;
				return strlen($bytes);
			},
		];
		if (defined('CURLOPT_PROTOCOLS_STR')) {
			$options[CURLOPT_PROTOCOLS_STR] = 'HTTPS';
		} elseif (defined('CURLPROTO_HTTPS')) {
			$options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
		}
		curl_setopt_array($ch, $options);
		$ok = curl_exec($ch);
		$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		$connected = curl_getinfo($ch, CURLINFO_PRIMARY_IP);
		if (is_string($connected) && $connected !== '' && !self::isPublicIp($connected)) {
			throw new OAuthError('invalid_client', 'The client metadata host did not connect to a public address.');
		}
		if ($ok === false || $status !== 200 || !is_array($doc = json_decode($body, true, 16))) {
			throw $error;
		}
		return $doc;
	}

	/** Compare the token hash in constant time. JSON may store an all-digit hash as an integer key. */
	private function personalRecord(array $db, string $opaque): ?array {
		$digest = self::digest($opaque);
		$records = $db['personal'] ?? [];
		if (!is_array($records) || $records === []) {
			hash_equals($digest, str_repeat('0', 64));
			return null;
		}
		$found = null;
		foreach ($records as $hash => $record) {
			$hash = (string)$hash;
			$compare = strlen($hash) === 64 ? $hash : str_repeat('0', 64);
			if (hash_equals($compare, $digest) && strlen($hash) === 64 && is_array($record)) {
				$found = $record;
			}
		}
		return $found;
	}

	private function pinPublicAddress(string $host): string {
		if (!function_exists('dns_get_record')) {
			throw new OAuthError('temporarily_unavailable', 'Cannot resolve the client metadata host.', 503);
		}
		$records = @dns_get_record($host, DNS_A | DNS_AAAA);
		if ($records === false || $records === []) {
			throw new OAuthError('temporarily_unavailable', 'Cannot resolve the client metadata host.', 503);
		}
		$v4 = null;
		$v6 = null;
		$saw = false;
		foreach ($records as $record) {
			if (!is_array($record)) {
				continue;
			}
			foreach (['ip' => false, 'ipv6' => true] as $field => $isV6) {
				$ip = $record[$field] ?? '';
				if (!is_string($ip) || $ip === '') {
					continue;
				}
				$saw = true;
				// One private address is enough to refuse the name. Do not connect to the public one instead.
				if (!self::isPublicIp($ip)) {
					throw new OAuthError('invalid_client', 'The client metadata host does not resolve to a public address.');
				}
				if ($isV6) {
					$v6 ??= '[' . $ip . ']';
				} else {
					$v4 ??= $ip;
				}
			}
		}
		if ($v4 !== null) {
			return $v4;
		}
		if ($v6 !== null) {
			return $v6;
		}
		if (!$saw) {
			throw new OAuthError('temporarily_unavailable', 'Cannot resolve the client metadata host.', 503);
		}
		throw new OAuthError('invalid_client', 'The client metadata host does not resolve to a public address.');
	}

	private static function field(array $params, string $key, ?string $default = null): string {
		$value = $params[$key] ?? $default;
		if (!is_string($value) || $value === '' || strlen($value) > 4096 || preg_match('/[\x00-\x1f\x7f]/', $value)) {
			throw new OAuthError('invalid_request', 'Missing or invalid ' . $key . '.');
		}
		return $value;
	}

	private static function invalidGrant(): OAuthError {
		return new OAuthError('invalid_grant', 'The grant is invalid, expired, or already used. Connect again.');
	}

	private static function base64Url(string $bytes): string {
		return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
	}

	private static function randomToken(): string {
		return self::base64Url(random_bytes(32));
	}

	private static function digest(string $value): string {
		return hash('sha256', $value);
	}

	/** Lock a stable inode, then atomically replace the JSON state while holding that lock. */
	private function state(bool $write, callable $callback): mixed {
		if (!is_dir($this->storageDir) && !@mkdir($this->storageDir, 0700, true) && !is_dir($this->storageDir)) {
			throw new RuntimeException('Cannot create private OAuth storage.');
		}
		$lockPath = $this->storageDir . '/oauth.lock';
		$lock = @fopen($lockPath, 'c+b');
		if (!$lock) {
			throw new RuntimeException('Cannot open the OAuth storage lock.');
		}
		$temp = null;
		try {
			if (!flock($lock, $write ? LOCK_EX : LOCK_SH)) {
				throw new RuntimeException('Cannot lock OAuth storage.');
			}
			$path = $this->storageDir . '/oauth.json';
			$db = ['client' => [], 'codes' => [], 'grants' => [], 'access' => [], 'refresh' => []];
			if (is_file($path)) {
				$bytes = file_get_contents($path);
				$decoded = $bytes === false ? null : json_decode($bytes, true);
				if (!is_array($decoded) || array_diff_key($db, $decoded) || array_filter($decoded, static fn($v): bool => !is_array($v))) {
					throw new RuntimeException('OAuth storage is unreadable.');
				}
				$db = $decoded;
			}
			$original = $db;
			if ($write) {
				$this->prune($db);
			}
			$result = $callback($db);
			if ($write) {
				$this->prune($db);
				if ($db === $original) {
					return $result;
				}
				$temp = tempnam($this->storageDir, '.oauth-');
				$json = json_encode($db, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
				if (!is_string($temp) || !chmod($temp, 0600) || file_put_contents($temp, $json) !== strlen($json) || !rename($temp, $path)) {
					throw new RuntimeException('Cannot commit OAuth storage.');
				}
				$temp = null;
			}
			return $result;
		} finally {
			if (is_string($temp) && is_file($temp)) {
				unlink($temp);
			}
			fclose($lock);
		}
	}

	private function prune(array &$db): void {
		$now = time();
		foreach (['grants', 'codes', 'access'] as $bucket) {
			foreach ($db[$bucket] as $hash => $record) {
				if ($record['expires'] <= $now) {
					unset($db[$bucket][$hash]);
				}
			}
		}
		if (isset($db['personal']) && is_array($db['personal'])) {
			foreach ($db['personal'] as $hash => $record) {
				if (!is_array($record) || ($record['expires'] ?? 0) <= $now) {
					unset($db['personal'][$hash]);
				}
			}
		}
		foreach (['access', 'refresh'] as $bucket) {
			foreach ($db[$bucket] as $hash => $record) {
				if (!isset($db['grants'][$record['grant']])) {
					unset($db[$bucket][$hash]);
				}
			}
		}
	}
}
