<?php
declare(strict_types=1);

final class FreshRSSMCPExtension extends Minz_Extension {
	public function init(): void {
		parent::init();
		require_once __DIR__ . '/lib/OAuth.php';
		require_once __DIR__ . '/lib/Reader.php';
		require_once __DIR__ . '/lib/Endpoint.php';

		$this->registerController('mcpReader');
		$this->registerViews();
		$this->registerTranslates();
		// Use the existing web entry point so OAuth clients can append their own query string.
		$this->registerHook(Minz_HookType::FreshrssInit, static function (): void {
			if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && !isset($_GET['c']) && !isset($_GET['a'])
				&& isset($_GET['response_type'], $_GET['client_id'], $_GET['resource'])
				&& $_GET['resource'] === \FreshRSSMCP\Endpoint::url()) {
				Minz_Request::forward(['c' => 'mcpReader', 'a' => 'authorize']);
			}
		});
		$this->registerHook(Minz_HookType::ApiMisc, [\FreshRSSMCP\Endpoint::class, 'handle']);
		$this->registerHook(Minz_HookType::MenuConfigurationEntry, static function (): string {
			if (!FreshRSS_Auth::hasAccess() || !FreshRSS_Auth::accessNeedsLogin()) {
				return '';
			}
			return '<li class="item"><a href="' . _url('mcpReader', 'account') . '">' . _t('ext.mcp.title') . '</a></li>';
		});
		if (Minz_Request::is('mcpReader', 'account')) {
			FreshRSS_View::appendScript($this->getFileUrl('connection.js'), async: false);
		}
	}
}
