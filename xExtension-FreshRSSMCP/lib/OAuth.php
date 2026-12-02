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

/** OAuth for one known public client and one read-only FreshRSS resource. */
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
			'response_type' => 'code', 'client_id' => self::CLIENT_ID, 'redirect_uri' => $redirect,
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
				'user' => $freshRssUser, 'subject' => $subject, 'redirect' => $request['redirect_uri'],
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
		$codeHash = self::digest(self::field($post, 'code'));
		$redirect = self::field($post, 'redirect_uri');
		$verifier = self::field($post, 'code_verifier');
		if (!preg_match('/^[A-Za-z0-9._~-]{43,128}$/D', $verifier)) {
			throw self::invalidGrant();
		}
		$challenge = self::base64Url(hash('sha256', $verifier, true));
		$result = $this->state(true, function (array &$db) use ($codeHash, $redirect, $challenge) {
			$code = $db['codes'][$codeHash] ?? null;
			if (!$code || !$this->activeAccount($code) || $code['redirect'] !== $redirect || !hash_equals($code['challenge'], $challenge)) {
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
				'user' => $code['user'], 'subject' => $code['subject'], 'scope' => $code['scope'], 'issuer' => $this->issuer, 'resource' => $this->resource,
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
		$scope = array_key_exists('scope', $post) ? self::scope($post) : null;
		$result = $this->state(true, function (array &$db) use ($hash, $scope) {
			$token = $db['refresh'][$hash] ?? null;
			$family = $token['grant'] ?? null;
			$grant = $db['grants'][$family] ?? null;
			if (!$grant || !$this->activeAccount($grant)) {
				return self::invalidGrant();
			}
			if ($token['used']) {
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

	public function userForToken(string $opaque): ?string {
		if (!preg_match('/^[A-Za-z0-9_-]{43}$/D', $opaque)) {
			return null;
		}
		return $this->state(false, function (array $db) use ($opaque): ?string {
			$access = $db['access'][self::digest($opaque)] ?? null;
			$grant = $db['grants'][$access['grant'] ?? ''] ?? null;
			if (!$grant || $access['expires'] <= time() || $grant['expires'] <= time() || !$this->activeAccount($grant)
					|| !in_array(self::READ, explode(' ', $access['scope'] ?? $grant['scope']), true)) {
				return null;
			}
			return $grant['user'];
		});
	}

	public function revoke(array $post): void {
		$this->requirePublicClient($post);
		$hash = self::digest(self::field($post, 'token'));
		$this->state(true, function (array &$db) use ($hash): void {
			$family = $db['access'][$hash]['grant'] ?? $db['refresh'][$hash]['grant'] ?? null;
			if ($family !== null && isset($db['grants'][$family]) && $this->matchesSite($db['grants'][$family])) {
				unset($db['grants'][$family]);
			}
		});
	}

	public function revokeUser(string $freshRssUser): void {
		$this->state(true, static function (array &$db) use ($freshRssUser): void {
			foreach (['grants', 'codes'] as $bucket) {
				foreach ($db[$bucket] as $hash => $record) {
					if ($record['user'] === $freshRssUser) {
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
		if (($params['client_id'] ?? null) !== self::CLIENT_ID || isset($params['client_secret'])
				|| isset($params['client_assertion']) || isset($params['client_assertion_type'])) {
			throw new OAuthError('invalid_client', 'This server accepts only the published ChatGPT PKCE public client.');
		}
	}

	private function clientRedirect(array $params): string {
		$this->requirePublicClient($params);
		$redirect = self::field($params, 'redirect_uri');
		$client = $this->state(false, static fn(array $db): array => $db['client']);
		if (($client['expires'] ?? 0) <= time()) {
			$document = $this->fetchClientDocument ? ($this->fetchClientDocument)() : $this->downloadClient();
			$methods = $document['token_endpoint_auth_methods_supported'] ?? [$document['token_endpoint_auth_method'] ?? ''];
			$redirects = $document['redirect_uris'] ?? null;
			if (($document['client_id'] ?? '') !== self::CLIENT_ID || !is_array($redirects) || !is_array($methods)
					|| !in_array('none', $methods, true)) {
				throw new OAuthError('invalid_client', 'ChatGPT client metadata does not authorize this public-client flow.');
			}
			$allowed = [];
			foreach ($redirects as $uri) {
				if (is_string($uri) && strlen($uri) <= 2048 && str_starts_with($uri, 'https://chatgpt.com/')
						&& !preg_match('/[\x00-\x20\x7f#\\\\]/', $uri)) {
					$allowed[] = $uri;
				}
			}
			$client = ['redirects' => $allowed, 'expires' => time() + 300];
			$this->state(true, static function (array &$db) use ($client): void { $db['client'] = $client; });
		}
		if (!in_array($redirect, $client['redirects'], true)) {
			throw new OAuthError('invalid_request', 'Redirect URI does not match ChatGPT’s published client metadata.');
		}
		return $redirect;
	}

	private function downloadClient(): array {
		$error = new OAuthError('temporarily_unavailable', 'Cannot load ChatGPT client metadata. Check outgoing HTTPS connectivity.', 503);
		if (!function_exists('curl_init') || !($ch = curl_init(self::CLIENT_ID))) {
			throw $error;
		}
		$body = '';
		curl_setopt_array($ch, [
			CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 8,
			CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_HTTPHEADER => ['Accept: application/json'],
			CURLOPT_USERAGENT => 'FreshRSS-MCP/1.0 (OAuth client discovery)',
			CURLOPT_WRITEFUNCTION => static function ($handle, string $bytes) use (&$body): int {
				if (strlen($body) + strlen($bytes) > 32768) {
					return 0;
				}
				$body .= $bytes;
				return strlen($bytes);
			},
		]);
		$ok = curl_exec($ch);
		$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		if ($ok === false || $status !== 200 || !is_array($doc = json_decode($body, true, 16))) {
			throw $error;
		}
		return $doc;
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
		foreach (['access', 'refresh'] as $bucket) {
			foreach ($db[$bucket] as $hash => $record) {
				if (!isset($db['grants'][$record['grant']])) {
					unset($db[$bucket][$hash]);
				}
			}
		}
	}
}
