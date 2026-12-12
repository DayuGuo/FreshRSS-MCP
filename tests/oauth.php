<?php
declare(strict_types=1);

require_once __DIR__ . '/../xExtension-FreshRSSMCP/lib/OAuth.php';

use FreshRSSMCP\OAuth;
use FreshRSSMCP\OAuthError;

function check(bool $value, string $label): void {
	if (!$value) {
		throw new RuntimeException($label);
	}
}

function expectError(string $expected, callable $action): void {
	try {
		$action();
	} catch (OAuthError $error) {
		check($error->error === $expected, 'Unexpected error: ' . $error->error);
		return;
	}
	throw new RuntimeException('Expected ' . $expected);
}

$worker = ($argv[1] ?? '') === '--race-worker';
$storage = $worker ? $argv[2] : sys_get_temp_dir() . '/freshrss-mcp-oauth-test-' . bin2hex(random_bytes(8));
define('USERS_PATH', $storage . '-users');
if (!$worker) {
	foreach (['Alice', 'Bob'] as $user) {
		mkdir(USERS_PATH . '/' . $user, 0700, true);
		touch(USERS_PATH . '/' . $user . '/config.php');
	}
}
$issuer = 'https://news.example/rss/api/misc.php/ChatGPTReader/oauth';
$resource = 'https://news.example/rss/api/misc.php/ChatGPTReader';
$redirect = 'https://chatgpt.com/connector_platform_oauth_redirect';
$published = [
	OAuth::CLIENT_ID => [$redirect],
	'https://claude.ai/oauth/mcp-oauth-client-metadata' => ['https://claude.ai/api/mcp/auth_callback'],
	'https://claude.ai/oauth/claude-code-client-metadata' => ['http://127.0.0.1/callback', 'http://localhost/callback'],
	'https://cursor.com/oauth/mcp-client.json' => ['https://www.cursor.com/agents/mcp/oauth/callback', 'http://localhost/callback'],
	'https://evil.example/oauth/client.json' => ['https://10.1.2.3/steal', 'https://127.0.0.1/callback', 'http://127.0.0.1/callback'],
	'https://internal.example/oauth/only-private.json' => ['https://192.168.0.5/cb', 'https://metadata.google.internal/cb'],
];
$document = static function (string $url) use ($published, $redirect): array {
	$known = isset($published[$url]);
	$doc = [
		'client_id' => $known ? $url : OAuth::CLIENT_ID,
		'redirect_uris' => $known ? $published[$url] : [$redirect],
		'token_endpoint_auth_method' => 'private_key_jwt',
		'token_endpoint_auth_methods_supported' => ['none', 'private_key_jwt'],
	];
	// Claude's public document publishes the singular method only.
	if ($url === 'https://claude.ai/oauth/mcp-oauth-client-metadata') {
		unset($doc['token_endpoint_auth_methods_supported']);
		$doc['token_endpoint_auth_method'] = 'none';
	}
	return $doc;
};
$service = new OAuth($storage, $issuer, $resource, in_array('--live-client', $argv, true) ? null : $document);
$verifier = str_repeat('p', 64);
$request = [
	'client_id' => OAuth::CLIENT_ID, 'redirect_uri' => $redirect, 'response_type' => 'code',
	'scope' => 'offline_access freshrss.read', 'resource' => $resource,
	'code_challenge_method' => 'S256', 'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
	'state' => 'with + %2F',
];

$create = function (string $name, array $overrides = []) use ($service, $request, $verifier, $resource, $redirect, $issuer): array {
	$expectRedirect = $overrides['redirect_uri'] ?? $redirect;
	$approved = $service->approve($service->validateAuthorization(array_replace($request, $overrides)), $name);
	check(str_starts_with($approved, $expectRedirect . '?'), 'Exact approved callback');
	parse_str((string)parse_url($approved, PHP_URL_QUERY), $fields);
	check($fields['iss'] === $issuer && $fields['state'] === $request['state'], 'Issuer and state echoed');
	return [
		'grant_type' => 'authorization_code', 'client_id' => $overrides['client_id'] ?? OAuth::CLIENT_ID, 'code' => $fields['code'],
		'resource' => $resource, 'code_verifier' => $verifier, 'redirect_uri' => $expectRedirect,
	];
};
if ($worker) {
	// This value is a synthetic test token returned only to the parent process.
	echo $service->token($create('Alice'))['access_token'];
	exit;
}

try {
	$meta = $service->metadata($issuer . '/authorize', $issuer . '/token', $issuer . '/revoke');
	check($meta['issuer'] === $issuer && $meta['token_endpoint_auth_methods_supported'] === ['none'], 'AS metadata');
	check($service->resourceMetadata()['resource'] === $resource, 'Resource metadata');
	check(OAuth::isPublicIp('8.8.8.8') && OAuth::isPublicIp('2001:4860:4860::8888'), 'Public addresses');
	check(!OAuth::isPublicIp('127.0.0.1') && !OAuth::isPublicIp('10.1.2.3') && !OAuth::isPublicIp('169.254.169.254'), 'Private and link-local addresses');
	check(!OAuth::isPublicIp('0.0.0.0') && !OAuth::isPublicIp('100.64.0.1') && !OAuth::isPublicIp('100.127.255.255'), 'Unspecified and carrier-grade NAT');
	check(!OAuth::isPublicIp('::1') && !OAuth::isPublicIp('fc00::1') && !OAuth::isPublicIp('::ffff:127.0.0.1') && !OAuth::isPublicIp('::ffff:8.8.8.8') && !OAuth::isPublicIp('not-an-ip'), 'Loopback and mapped addresses');

	expectError('invalid_target', fn() => $service->validateAuthorization(array_replace($request, ['resource' => 'https://other.example'])));
	expectError('invalid_request', fn() => $service->validateAuthorization(array_replace($request, ['code_challenge_method' => 'plain'])));
	expectError('invalid_client', fn() => $service->validateAuthorization(array_replace($request, ['client_id' => 'https://other.example'])));
	expectError('invalid_scope', fn() => $service->validateAuthorization(array_replace($request, ['scope' => 'freshrss.write'])));
	expectError('invalid_request', fn() => $service->validateAuthorization(array_replace($request, ['redirect_uri' => $redirect . '/unregistered'])));
	expectError('invalid_client', fn() => $service->validateAuthorization(array_replace($request, ['client_id' => 'https://127.0.0.1/oauth/client.json'])));
	expectError('invalid_client', fn() => $service->validateAuthorization(array_replace($request, ['client_id' => 'http://claude.ai/oauth/mcp-oauth-client-metadata'])));
	expectError('invalid_client', fn() => $service->validateAuthorization(array_replace($request, ['client_id' => 'https://metadata.google.internal/computeMetadata/v1'])));
	$claude = 'https://claude.ai/oauth/mcp-oauth-client-metadata';
	$claudeRedirect = 'https://claude.ai/api/mcp/auth_callback';
	check($service->validateAuthorization(array_replace($request, ['client_id' => $claude, 'redirect_uri' => $claudeRedirect]))['client_id'] === $claude, 'Claude CIMD client');
	$loop = $service->validateAuthorization(array_replace($request, [
		'client_id' => 'https://claude.ai/oauth/claude-code-client-metadata',
		'redirect_uri' => 'http://127.0.0.1:49152/callback',
	]));
	check($loop['redirect_uri'] === 'http://127.0.0.1:49152/callback', 'Loopback port is ignored');
	check($service->validateAuthorization(array_replace($request, [
		'client_id' => 'https://claude.ai/oauth/claude-code-client-metadata',
		'redirect_uri' => 'http://localhost:3118/callback',
	]))['redirect_uri'] === 'http://localhost:3118/callback', 'localhost loopback port is ignored');
	expectError('invalid_request', fn() => $service->validateAuthorization(array_replace($request, [
		'client_id' => 'https://claude.ai/oauth/claude-code-client-metadata',
		'redirect_uri' => 'http://127.0.0.1:49152/steal',
	])));
	expectError('invalid_request', fn() => $service->validateAuthorization(array_replace($request, [
		'client_id' => 'https://claude.ai/oauth/mcp-oauth-client-metadata',
		'redirect_uri' => 'http://localhost:3118/callback',
	])));
	check($service->validateAuthorization(array_replace($request, [
		'client_id' => 'https://cursor.com/oauth/mcp-client.json',
		'redirect_uri' => 'https://www.cursor.com/agents/mcp/oauth/callback',
	]))['client_id'] === 'https://cursor.com/oauth/mcp-client.json', 'Redirect host may differ from the client host');
	expectError('invalid_client', fn() => $service->validateAuthorization(array_replace($request, [
		'client_id' => 'https://internal.example/oauth/only-private.json',
		'redirect_uri' => 'https://192.168.0.5/cb',
	])));
	expectError('invalid_request', fn() => $service->validateAuthorization(array_replace($request, [
		'client_id' => 'https://evil.example/oauth/client.json',
		'redirect_uri' => 'https://10.1.2.3/steal',
	])));
	expectError('invalid_request', fn() => $service->validateAuthorization(array_replace($request, [
		'client_id' => 'https://evil.example/oauth/client.json',
		'redirect_uri' => 'https://127.0.0.1/callback',
	])));
	check($service->validateAuthorization(array_replace($request, [
		'client_id' => 'https://evil.example/oauth/client.json',
		'redirect_uri' => 'http://127.0.0.1:49152/callback',
	]))['redirect_uri'] === 'http://127.0.0.1:49152/callback', 'Private https redirects are dropped and http loopback remains');
	check($service->errorRedirect(array_replace($request, ['redirect_uri' => 'https://other.example']), new OAuthError('invalid_request', 'Bad')) === null, 'Unverified redirect');

	check(str_contains($service->deny($request), 'error=access_denied'), 'Deny returns OAuth error');
	$command = [PHP_BINARY];
	if (str_contains(strtolower(basename(PHP_BINARY)), 'frankenphp')) {
		$command[] = 'php-cli';
	}
	array_push($command, __FILE__, '--race-worker', $storage);
	$workers = [];
	for ($i = 0; $i < 4; ++$i) {
		$process = proc_open($command, [1 => ['pipe', 'w']], $pipes);
		check(is_resource($process), 'Start concurrent consent process');
		$workers[] = [$process, $pipes[1]];
	}
	foreach ($workers as [$process, $pipe]) {
		$access = stream_get_contents($pipe);
		fclose($pipe);
		check(proc_close($process) === 0 && is_string($access) && $service->userForToken($access) === 'Alice', 'Concurrent grants all survive');
	}

	$authorization = $create('Alice');
	expectError('invalid_grant', fn() => $service->token(array_replace($authorization, ['code_verifier' => str_repeat('q', 64)])));
	expectError('invalid_grant', fn() => $service->token(array_replace($authorization, ['redirect_uri' => $redirect . '/wrong'])));
	expectError('invalid_client', fn() => $service->token(array_replace($authorization, ['client_secret' => 'unexpected'])));
	$alice = $service->token($authorization);
	check($service->userForToken($alice['access_token']) === 'Alice', 'Read for authenticated user');
	check(isset($alice['refresh_token']), 'Offline access granted');
	$bob = $service->token($create('Bob', ['scope' => 'freshrss.read']));
	check($bob['scope'] === OAuth::READ && $service->userForToken($bob['access_token']) === 'Bob' && !isset($bob['refresh_token']), 'Read-only grant without offline access');

	$otherEndpoint = new OAuth($storage, $issuer, $resource . '/new', $document);
	check($otherEndpoint->userForToken($alice['access_token']) === null, 'Wrong resource rejects valid token');
	$restarted = new OAuth($storage, $issuer, $resource, static function (string $url): never {
		throw new RuntimeException('Cached CIMD should be used');
	});
	check($restarted->userForToken($alice['access_token']) === 'Alice', 'Read after restarting');
	$restarted->validateAuthorization($request);
	$refresh = ['client_id' => OAuth::CLIENT_ID, 'grant_type' => 'refresh_token', 'refresh_token' => $alice['refresh_token']];
	$narrow = $restarted->token($refresh + ['scope' => OAuth::READ]);
	check($narrow['scope'] === OAuth::READ && $service->userForToken($narrow['access_token']) === 'Alice', 'Narrow the scope of this access token');
	check(isset($narrow['refresh_token']) && $narrow['refresh_token'] !== $alice['refresh_token'], 'Narrowed access still rotates the offline grant');
	$next = $service->token(array_replace($refresh, ['refresh_token' => $narrow['refresh_token']]));
	check($next['scope'] === $alice['scope'] && $next['refresh_token'] !== $narrow['refresh_token'], 'Omitting scope uses the original grant on later refresh');
	$explicit = $service->token(array_replace($refresh, ['refresh_token' => $next['refresh_token'], 'scope' => $alice['scope']]));
	check($explicit['scope'] === $alice['scope'] && isset($explicit['refresh_token']), 'Original scope remains available explicitly');
	expectError('invalid_grant', fn() => $service->token($refresh));
	check($service->userForToken($next['access_token']) === null, 'Refresh replay revoked its token family');
	check($service->userForToken($narrow['access_token']) === null && $service->userForToken($explicit['access_token']) === null, 'Revocation covers every access token in the downscoped and renewed grant');
	check($service->userForToken($bob['access_token']) === 'Bob', 'Other user untouched');
	$singleUse = $create('Alice');
	$issued = $service->token($singleUse);
	expectError('invalid_grant', fn() => $service->token($singleUse));
	check($service->userForToken($issued['access_token']) === null, 'Code replay revoked its grant');
	$pending = $create('Alice');
	$issued = $service->token($create('Alice'));
	$service->revokeUser('Alice');
	check($service->userForToken($issued['access_token']) === null, 'Per-user revoke invalidates issued tokens');
	expectError('invalid_grant', fn() => $service->token($pending));
	$service->revoke(['client_id' => OAuth::CLIENT_ID, 'token' => $bob['access_token']]);
	check($service->userForToken($bob['access_token']) === null, 'RFC 7009 revoke');
	$claudeGrant = $create('Alice', ['client_id' => $claude, 'redirect_uri' => $claudeRedirect]);
	expectError('invalid_grant', fn() => $service->token(array_replace($claudeGrant, ['client_id' => OAuth::CLIENT_ID])));
	$claudeTokens = $service->token($claudeGrant);
	check($service->userForToken($claudeTokens['access_token']) === 'Alice', 'Another public client can be approved');
	check($service->userForToken('frmcp_' . str_repeat('a', 43)) === null, 'Unknown personal token');
	$pat = $service->issuePersonalToken('Alice');
	check(str_starts_with($pat, 'frmcp_') && $service->userForToken($pat) === 'Alice', 'Personal token');
	$replaced = $service->issuePersonalToken('Alice');
	check($pat !== $replaced && $service->userForToken($pat) === null && $service->userForToken($replaced) === 'Alice', 'Personal token rotation');
	check($otherEndpoint->userForToken($replaced) === null, 'Personal token is bound to the resource');
	$service->revoke(['client_id' => OAuth::CLIENT_ID, 'token' => $replaced]);
	check($service->userForToken($replaced) === null, 'RFC 7009 revokes a personal token');
	$personalDisk = file_get_contents($storage . '/oauth.json');
	check(is_string($personalDisk) && !str_contains($personalDisk, $pat) && !str_contains($personalDisk, $replaced), 'Personal tokens absent from disk');
	$beforeDeletion = $service->token($create('Alice'));
	$pending = $create('Alice');
	unlink(USERS_PATH . '/Alice/freshrss-mcp-subject');
	unlink(USERS_PATH . '/Alice/config.php');
	rmdir(USERS_PATH . '/Alice');
	check($service->userForToken($beforeDeletion['access_token']) === null, 'Deleted FreshRSS account');
	expectError('access_denied', fn() => $create('Alice'));
	check(!is_dir(USERS_PATH . '/Alice'), 'OAuth never recreates a deleted account');
	mkdir(USERS_PATH . '/Alice', 0700);
	touch(USERS_PATH . '/Alice/config.php');
	$replacement = $service->token($create('Alice'));
	check($service->userForToken($replacement['access_token']) === 'Alice', 'Replacement account can grant access');
	check($service->userForToken($beforeDeletion['access_token']) === null, 'Replacement username rejects old user access tokens');
	expectError('invalid_grant', fn() => $service->token($pending));
	expectError('invalid_grant', fn() => $service->token(array_replace($refresh, ['refresh_token' => $beforeDeletion['refresh_token']])));
	$expired = $create('Bob');
	$oldRecord = $service->token($create('Bob', ['scope' => OAuth::READ]));
	// v0.1.0 kept the access token's scope on its grant.
	$stored = json_decode(file_get_contents($storage . '/oauth.json'), true, 32, JSON_THROW_ON_ERROR);
	unset($stored['access'][hash('sha256', $oldRecord['access_token'])]['scope']);
	$stored['codes'][hash('sha256', $expired['code'])]['expires'] = time() - 1;
	$stored['access'][hash('sha256', $replacement['access_token'])]['expires'] = time() - 1;
	file_put_contents($storage . '/oauth.json', json_encode($stored, JSON_THROW_ON_ERROR));
	check($service->userForToken($oldRecord['access_token']) === 'Bob', 'Pre-upgrade access token retains its approved scope');
	check($service->userForToken($replacement['access_token']) === null, 'Expired access token rejected');
	expectError('invalid_grant', fn() => $service->token($expired));
	$disk = file_get_contents($storage . '/oauth.json');
	check(is_string($disk) && !str_contains($disk, $alice['access_token']) && !str_contains($disk, $alice['refresh_token']) && !str_contains($disk, $authorization['code']), 'Credentials absent from disk');
	echo "OAuth authorization, concurrent grants, callback, expiry, rotation, replay, revocation and account lifecycle passed.\n";
} finally {
	foreach (glob($storage . '/*') ?: [] as $file) {
		unlink($file);
	}
	if (is_dir($storage)) {
		rmdir($storage);
	}
	foreach (glob(USERS_PATH . '/*') ?: [] as $dir) {
		foreach (glob($dir . '/*') ?: [] as $file) {
			unlink($file);
		}
		rmdir($dir);
	}
	rmdir(USERS_PATH);
}
