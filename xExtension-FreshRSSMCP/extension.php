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
