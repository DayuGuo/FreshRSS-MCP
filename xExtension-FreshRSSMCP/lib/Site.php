<?php
declare(strict_types=1);

namespace FreshRSSMCP;

use InvalidArgumentException;

/** All public URLs originate in the installer's configuration, never in incoming Host headers. */
final class Site {
	public readonly string $base;
	public readonly string $resource;
	public readonly string $issuer;
	public readonly string $discoveryPath;
	public readonly string $discoveryUrl;

	public function __construct(string $address) {
		$base = rtrim($address, '/');
		$parts = parse_url($base);
		$path = $parts['path'] ?? '';
		if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
			|| isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
			|| !filter_var($base, FILTER_VALIDATE_URL) || !preg_match('#^(?:/[A-Za-z0-9_.~-]+)*$#D', $path)
			|| preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path)) {
			throw new InvalidArgumentException('Provide the public HTTPS base URL of FreshRSS, without /i/, credentials, query or fragment.');
		}
		$this->base = $base;
		$this->resource = $base . '/api/misc.php?ext=FreshRSSMCP';
		$this->issuer = $base . '/freshrss-mcp.json';
		$this->discoveryPath = '/.well-known/oauth-authorization-server' . $path . '/freshrss-mcp.json';
		$this->discoveryUrl = 'https://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . $this->discoveryPath;
	}

	public function metadata(OAuth $oauth): array {
		return $oauth->metadata($this->base . '/i/?c=mcpReader&a=authorize',
			$this->resource . '&route=token', $this->resource . '&route=revoke');
	}
}
