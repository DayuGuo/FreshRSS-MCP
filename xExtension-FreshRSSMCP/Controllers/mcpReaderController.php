<?php
declare(strict_types=1);

use FreshRSSMCP\Endpoint;
use FreshRSSMCP\OAuth;
use FreshRSSMCP\OAuthError;

final class FreshRSSMCP_View extends FreshRSS_View {
	public string $mcpPending = '';
	public string $mcpError = '';
	public string $mcpToken = '';
	public string $mcpClient = '';
	public string $mcpRedirect = '';
	public bool $mcpLoopback = false;
}

final class FreshExtension_mcpReader_Controller extends FreshRSS_ActionController {
	private const PENDING = 'freshrss_mcp_pending';
	private const TOKEN_FLASH = 'freshrss_mcp_token';

	public function __construct() {
		parent::__construct(FreshRSSMCP_View::class);
	}

	public function firstAction(): void {
		header('Cache-Control: private, no-store');
		header('Referrer-Policy: no-referrer');
		header_remove('Last-Modified');
		header_remove('ETag');
		$this->_csp(['default-src' => "'self'", 'frame-ancestors' => "'none'", 'form-action' => "'self' https://chatgpt.com"]);
		FreshRSS_View::prependTitle(_t('ext.mcp.title') . ' · ');
	}

	public function accountAction(): void {
		if (!$this->requireLogin(['c' => 'mcpReader', 'a' => 'account'])) {
			return;
		}
		$this->view->mcpToken = $this->takeToken();
	}

	public function tokenAction(): void {
		if (!FreshRSS_Auth::accessNeedsLogin() || !FreshRSS_Auth::hasAccess()
			|| !Minz_Request::isPost() || !FreshRSS_Auth::isCsrfOk()) {
			$this->problem(403, _t('ext.mcp.denied'));
			return;
		}
		if (!FreshRSS_Context::systemConf()->api_enabled) {
			$this->problem(403, _t('ext.mcp.enable'));
			return;
		}
		try {
			$token = Endpoint::oauth()->issuePersonalToken((string)Minz_User::name());
			$this->stashToken($token);
			Minz_Request::forward(['c' => 'mcpReader', 'a' => 'account'], true);
		} catch (OAuthError $error) {
			$this->problem($error->httpStatus, $error->getMessage());
		} catch (Throwable $error) {
			$this->problem(503, _t('ext.mcp.unavailable'));
		}
	}

	public function revokeAction(): void {
		if (!FreshRSS_Auth::accessNeedsLogin() || !FreshRSS_Auth::hasAccess()
			|| !Minz_Request::isPost() || !FreshRSS_Auth::isCsrfOk()) {
			$this->problem(403, _t('ext.mcp.denied'));
			return;
		}
		Endpoint::oauth()->revokeUser((string)Minz_User::name());
		Minz_Request::good(_t('ext.mcp.revoked'), ['c' => 'mcpReader', 'a' => 'account']);
	}

	public function authorizeAction(): void {
		if (!FreshRSS_Auth::accessNeedsLogin() || !FreshRSS_Context::systemConf()->api_enabled) {
			$this->problem(403, _t('ext.mcp.enable'));
			return;
		}
		if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'POST'], true)) {
			header('Allow: GET, POST');
			$this->problem(405, _t('ext.mcp.denied'));
			return;
		}
		try {
			$oauth = Endpoint::oauth();
			$post = Minz_Request::isPost();
			$id = $post ? ($_POST['pending'] ?? null) : ($_GET['pending'] ?? null);
			if ($id === null && !$post) {
				$query = $_GET;
				unset($query['c'], $query['a']);
				$query = $oauth->validateAuthorization($query);
				$id = bin2hex(random_bytes(16));
				$this->saveRequest($id, $query);
			}
			if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)) {
				$this->problem(400, _t('ext.mcp.expired'));
				return;
			}
			$return = ['c' => 'mcpReader', 'a' => 'authorize', 'params' => ['pending' => $id]];
			if (!$this->requireLogin($return)) {
				return;
			}
			$user = (string)Minz_User::name();
			// FreshRSS checks all incoming form POSTs at bootstrap. Require the same protection here as well.
			if ($post && (!FreshRSS_Auth::isCsrfOk() || !in_array($_POST['decision'] ?? '', ['allow', 'deny'], true))) {
				$this->problem(403, _t('ext.mcp.denied'));
				return;
			}
			$query = $this->pendingForUser($id, $user, $post);
			if ($query === null) {
				$this->problem(400, _t('ext.mcp.expired'));
				return;
			}
			if (!$post) {
				$this->view->mcpPending = $id;
				$this->view->mcpClient = self::hostOf((string)($query['client_id'] ?? ''));
				$this->view->mcpRedirect = self::hostOf((string)($query['redirect_uri'] ?? ''));
				$this->view->mcpLoopback = OAuth::isLoopbackHost($this->view->mcpRedirect);
				return;
			}
			// Both OAuth operations revalidate the stored request and the client's published metadata.
			$redirect = $_POST['decision'] === 'allow' ? $oauth->approve($query, $user) : $oauth->deny($query);
			header('Location: ' . $redirect, true, 303);
			exit;
		} catch (OAuthError $error) {
			if (isset($oauth, $query) && is_array($query)) {
				$redirect = $oauth->errorRedirect($query, $error);
				if ($redirect !== null) {
					header('Location: ' . $redirect, true, 303);
					exit;
				}
			}
			$this->problem($error->httpStatus, $error->getMessage());
		} catch (Exception $error) {
			// Installation errors must never expose credentials, private filesystem paths or pending request parameters.
			$this->problem(503, _t('ext.mcp.unavailable'));
		}
	}

	private function stashToken(string $token): void {
		Minz_Session::lock();
		try {
			// FreshRSS paramArray keeps only string values at this level, so the deadline is stored as text.
			Minz_Session::_param(self::TOKEN_FLASH, ['value' => $token, 'expires' => (string)(time() + 120)]);
		} finally {
			Minz_Session::unlock();
		}
	}

	private function takeToken(): string {
		Minz_Session::lock();
		try {
			$saved = Minz_Session::paramArray(self::TOKEN_FLASH);
			Minz_Session::_param(self::TOKEN_FLASH, []);
			$value = $saved['value'] ?? '';
			$expires = $saved['expires'] ?? 0;
			if (!is_string($value) || !preg_match('/^frmcp_[A-Za-z0-9_-]{43}$/D', $value)
				|| !is_numeric($expires) || (int)$expires < time()) {
				return '';
			}
			return $value;
		} finally {
			Minz_Session::unlock();
		}
	}

	private static function hostOf(string $uri): string {
		$host = parse_url($uri, PHP_URL_HOST);
		return is_string($host) && $host !== '' ? $host : $uri;
	}

	private function requireLogin(array $return): bool {
		if (!FreshRSS_Auth::accessNeedsLogin()) {
			$this->problem(403, _t('ext.mcp.enable'));
			return false;
		}
		if (!FreshRSS_Auth::hasAccess()) {
			Minz_Request::forward(['c' => 'auth', 'a' => 'login',
				'params' => ['original_request' => Minz_Url::serialize($return)]], true);
			return false;
		}
		return true;
	}

	private function saveRequest(string $id, array $query): void {
		Minz_Session::lock();
		try {
			$pending = Minz_Session::paramArray(self::PENDING);
			$pending = array_filter($pending, static fn ($item): bool => is_array($item) && $item['expires'] > time());
			$pending = array_slice($pending, -7, null, true);
			$pending[$id] = ['query' => $query, 'expires' => time() + 600, 'user' => null];
			Minz_Session::_param(self::PENDING, $pending);
		} finally {
			Minz_Session::unlock();
		}
	}

	/** Bind the displayed consent to this account; consume the stored request atomically on POST. */
	private function pendingForUser(string $id, string $user, bool $consume): ?array {
		Minz_Session::lock();
		try {
			$pending = Minz_Session::paramArray(self::PENDING);
			$item = $pending[$id] ?? null;
			if (!is_array($item) || $item['expires'] <= time()
				|| ($item['user'] !== null && $item['user'] !== $user)
				|| ($consume && $item['user'] !== $user)) {
				return null;
			}
			if ($consume) {
				unset($pending[$id]);
			} else {
				$pending[$id]['user'] = $user;
			}
			Minz_Session::_param(self::PENDING, $pending);
			return $item['query'];
		} finally {
			Minz_Session::unlock();
		}
	}

	private function problem(int $status, string $message): void {
		http_response_code($status);
		$this->view->mcpError = $message;
		$this->view->_path('mcpReader/problem.phtml');
	}
}
