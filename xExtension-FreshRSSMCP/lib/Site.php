<?php
declare(strict_types=1);

namespace FreshRSSMCP;

use InvalidArgumentException;

/** All public URLs originate in the installer's configuration, never in incoming Host headers. */
final class Site {
	public readonly string $base;
	public readonly string $origin;
	public readonly string $resource;
	public readonly string $issuer;
	public readonly string $discoveryPath;
	public readonly string $discoveryUrl;

	public function __construct(string $address) {
		$base = rtrim($address, '/');
		$parts = parse_url($base);
		$path = $parts['path'] ?? '';
		if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])
			|| isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
			|| !filter_var($base, FILTER_VALIDATE_URL) || !preg_match('#^(?:/[A-Za-z0-9_.~-]+)*$#D', $path)
			|| preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path)) {
			throw new InvalidArgumentException('Provide the public HTTPS base URL of FreshRSS, without /i/, credentials, query or fragment.');
		}
		$port = $parts['port'] ?? 443;
		$this->origin = 'https://' . strtolower($parts['host']) . ($port === 443 ? '' : ':' . $port);
		$this->base = $this->origin . $path;
		$this->resource = $this->base . '/api/misc.php?ext=FreshRSSMCP';
		$this->issuer = $this->base . '/freshrss-mcp.json';
		$this->discoveryPath = '/.well-known/oauth-authorization-server' . $path . '/freshrss-mcp.json';
		$this->discoveryUrl = $this->origin . $this->discoveryPath;
	}

	public function metadata(OAuth $oauth): array {
		return $oauth->metadata($this->base . '/i/index.php',
			$this->resource . '&route=token', $this->resource . '&route=revoke');
	}
}
