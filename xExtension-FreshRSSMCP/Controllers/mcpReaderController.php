<?php
declare(strict_types=1);

use FreshRSSMCP\Endpoint;
use FreshRSSMCP\OAuthError;

final class FreshRSSMCP_View extends FreshRSS_View {
	public string $mcpPending = '';
	public string $mcpError = '';
}

final class FreshExtension_mcpReader_Controller extends FreshRSS_ActionController {
	private const PENDING = 'freshrss_mcp_pending';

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
		$this->requireLogin(['c' => 'mcpReader', 'a' => 'account']);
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
				return;
			}
			// Both OAuth operations revalidate the stored request and the current ChatGPT registration.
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
