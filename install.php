<?php
declare(strict_types=1);

use FreshRSSMCP\OAuth;
use FreshRSSMCP\Site;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

function makeDirectory(string $path): void {
	if (is_dir($path)) { return; }
	makeDirectory(dirname($path));
	if (!@mkdir($path, 0755)) {
		if (is_dir($path)) { return; } // Another installer created the shared parent.
		throw new RuntimeException("Cannot create directory: $path");
	}
	if (!chmod($path, 0755)) { throw new RuntimeException("Cannot make public directory traversable: $path"); }
}

function writePublicFile(string $path, string $contents): void {
	$temp = tempnam(dirname($path), '.frmcp-');
	if (!$temp || realpath(dirname($temp)) !== realpath(dirname($path))) {
		throw new RuntimeException("Cannot create a temporary file next to $path");
	}
	try {
		if (file_put_contents($temp, $contents) !== strlen($contents) || !chmod($temp, 0644) || !rename($temp, $path)) {
			throw new RuntimeException("Cannot publish $path");
		}
	} finally {
		if (is_file($temp)) { unlink($temp); }
	}
}

function jsonFile(array $data): string {
	return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
}

function copyBundle(string $from, string $to): void {
	makeDirectory($to);
	foreach (new DirectoryIterator($from) as $entry) {
		if ($entry->isDot()) { continue; }
		if ($entry->isLink()) { throw new RuntimeException('Unexpected symlink in extension package.'); }
		$name = $entry->getFilename();
		if ($entry->isDir()) {
			copyBundle($entry->getPathname(), "$to/$name");
		} elseif ($entry->isFile() && $name !== 'site.json') {
			if (!copy($entry->getPathname(), "$to/$name") || !chmod("$to/$name", 0644)) {
				throw new RuntimeException("Cannot copy $name");
			}
		}
	}
}

/** Used only for temporary/previous directories owned by this installer. Do not follow links. */
function removeTree(string $path): void {
	if (is_link($path) || !is_dir($path)) { unlink($path); return; }
	foreach (new DirectoryIterator($path) as $entry) {
		if (!$entry->isDot()) { removeTree($entry->getPathname()); }
	}
	rmdir($path);
}

function isOurBundle(string $path): bool {
	if (is_link($path) || !is_file("$path/metadata.json")) { return false; }
	$meta = json_decode((string)file_get_contents("$path/metadata.json"), true);
	return ($meta['entrypoint'] ?? null) === 'FreshRSSMCP'
		&& ($meta['url'] ?? null) === 'https://github.com/DayuGuo/FreshRSS-MCP';
}

function recoverInstallation(string $extensions, string $work, string $dest): array {
	// 0.1.0 kept its temporary directories in the top level FreshRSS scans.
	// Quarantine recognisable leftovers first; unrelated files are left alone.
	$legacyDocuments = [];
	foreach (scandir($extensions) ?: [] as $name) {
		if ($name !== '.freshrss-mcp-previous' && !preg_match('/^\.freshrss-mcp-stage-[0-9a-f]{12}$/D', $name)) { continue; }
		$path = "$extensions/$name";
		if (!isOurBundle($path)) { continue; }
		$legacyDocuments[] = previousDiscovery($path);
		$restore = $name === '.freshrss-mcp-previous' && !file_exists($dest) && !is_link($dest)
			&& is_file("$path/site.json");
		$target = $restore ? $dest : "$work/legacy-" . bin2hex(random_bytes(6));
		if (!rename($path, $target)) { throw new RuntimeException("Cannot recover old installation directory: $path"); }
		if (!$restore) { removeTree($target); }
	}
	$previous = "$work/previous";
	if (is_dir($previous) && !file_exists($dest) && !is_link($dest)) {
		if (!isOurBundle($previous) || !is_file("$previous/site.json") || !rename($previous, $dest)) {
			throw new RuntimeException('Cannot restore previous installation.');
		}
	}
	return $legacyDocuments;
}

/** Read the fingerprint recorded by the old installer (0.1.0 only recorded its original URL). */
function previousDiscovery(string $dest): ?array {
	if (!isOurBundle($dest) || !is_file("$dest/site.json")) { return null; }
	$config = json_decode((string)file_get_contents("$dest/site.json"), true, 8, JSON_THROW_ON_ERROR);
	$base = $config['public_url'] ?? '';
	$site = new Site($base);
	if (isset($config['discovery_sha256'])) {
		return [$site->discoveryPath, $config['discovery_sha256']];
	}
	// Preserve the old issuer spelling and URL query parameters byte-for-byte for adoption.
	$resource = $base . '/api/misc.php?ext=FreshRSSMCP';
	$oauth = new OAuth('', $base . '/freshrss-mcp.json', $resource);
	$legacy = $oauth->metadata($base . '/i/?c=mcpReader&a=authorize', $resource . '&route=token', $resource . '&route=revoke');
	return [$site->discoveryPath, hash('sha256', jsonFile($legacy))];
}

try {
	$options = getopt('', ['freshrss:', 'url:', 'web-root:', 'help']);
	if (isset($options['help'])) {
		echo "php install.php --freshrss=/var/www/FreshRSS [--url=https://rss.example.org] [--web-root=/path/to/domain/document-root]\n";
		exit;
	}
	if (PHP_VERSION_ID < 80200 || !extension_loaded('curl')) {
		throw new RuntimeException('Use the FreshRSS PHP 8.2+ CLI with ext-curl enabled.');
	}
	$root = realpath($options['freshrss'] ?? '/var/www/FreshRSS');
	if ($root === false || !is_file("$root/p/api/misc.php") || !is_file("$root/constants.php")) {
		throw new RuntimeException('FreshRSS not found. Pass --freshrss=/absolute/path/to/FreshRSS.');
	}
	require "$root/constants.php";
	if (version_compare(FRESHRSS_VERSION, '1.31.0', '<')) {
		throw new RuntimeException('This release targets FreshRSS 1.31 or later.');
	}
	require_once __DIR__ . '/xExtension-FreshRSSMCP/lib/Site.php';
	require_once __DIR__ . '/xExtension-FreshRSSMCP/lib/OAuth.php';
	$address = $options['url'] ?? '';
	if ($address === '' && is_readable(DATA_PATH . '/config.php')) {
		$system = require DATA_PATH . '/config.php';
		$address = $system['base_url'] ?? '';
	}
	$site = new Site($address);
	$webRoot = realpath($options['web-root'] ?? "$root/p");
	if (!$webRoot || !is_dir($webRoot)) { throw new RuntimeException('The domain document root does not exist.'); }
	$discoveryFile = $webRoot . $site->discoveryPath;
	$oauth = new OAuth('', $site->issuer, $site->resource);
	$metadata = $site->metadata($oauth);
	$document = jsonFile($metadata);
	$extensions = THIRDPARTY_EXTENSIONS_PATH;
	if (!is_dir($extensions) || !is_writable($extensions)) {
		throw new RuntimeException("The extension directory must be writable by the installer: $extensions");
	}
	$lock = fopen($extensions . '/.freshrss-mcp-install.lock', 'c');
	if (!$lock || !flock($lock, LOCK_EX)) { throw new RuntimeException('Cannot acquire the extension installation lock.'); }
	$dest = $extensions . '/xExtension-FreshRSSMCP';
	// FreshRSS enumerates even hidden top-level directories. Only complete active bundles belong there.
	$work = $extensions . '/.freshrss-mcp-install';
	if (is_link($work) || (!is_dir($work) && !mkdir($work, 0700))) {
		throw new RuntimeException("Cannot create installer workspace: $work");
	}
	$marker = "$work/owner";
	if (array_diff(scandir($work) ?: [], ['.', '..']) === []) {
		if (file_put_contents($marker, "FreshRSS-MCP\n") === false) { throw new RuntimeException("Cannot mark $work"); }
	}
	if (is_link($marker) || !is_file($marker) || file_get_contents($marker) !== "FreshRSS-MCP\n") {
		throw new RuntimeException("Unmanaged directory already exists at $work");
	}
	$backup = "$work/previous";
	$staging = "$work/next";
	$expected = recoverInstallation($extensions, $work, $dest);
	if (is_link($dest) || (file_exists($dest) && (!isOurBundle($dest) || !is_file("$dest/site.json")))) {
		throw new RuntimeException("Unmanaged extension already exists at $dest.");
	}
	if (is_link($staging) || is_link($backup)) { throw new RuntimeException('Unexpected symlink in installer workspace.'); }
	// Check under the installation lock. The last published document may belong to a pending activation.
	foreach ([$dest, $staging, $backup] as $candidate) { $expected[] = previousDiscovery($candidate); }
	$existing = null;
	if (file_exists($discoveryFile) || is_link($discoveryFile)) {
		if (!is_link($discoveryFile) && is_file($discoveryFile)) { $existing = file_get_contents($discoveryFile); }
		if (!is_string($existing) || ($existing !== $document
			&& !in_array([$site->discoveryPath, hash('sha256', $existing)], $expected, true))) {
			throw new RuntimeException("Another or modified discovery document exists at $discoveryFile. Inspect it before installing.");
		}
	}
	makeDirectory(dirname($discoveryFile));
	if (is_dir($staging)) { removeTree($staging); }
	if (is_dir($backup)) {
		// The destination is active. A previous run may have stopped halfway through deleting this backup.
		removeTree($backup);
	}
	// Keep a failed stage for recovery if publishing succeeds before the activation rename.
	copyBundle(__DIR__ . '/xExtension-FreshRSSMCP', $staging);
	writePublicFile("$staging/site.json", jsonFile(['public_url' => $site->base, 'discovery_sha256' => hash('sha256', $document)]));
	// A read-only mount containing the right discovery document is also supported.
	if ($existing !== $document) { writePublicFile($discoveryFile, $document); }
	if (is_dir($dest) && !rename($dest, $backup)) { throw new RuntimeException('Cannot stage previous installation.'); }
	if (!rename($staging, $dest)) {
		if (is_dir($backup)) { rename($backup, $dest); }
		throw new RuntimeException('Cannot activate extension files.');
	}
	if (is_dir($backup)) { removeTree($backup); }
	echo "Installed FreshRSS-MCP in $dest\nOAuth discovery file: $discoveryFile\n";
	echo "Public discovery URL: {$site->discoveryUrl}\nMCP URL: {$site->resource}\n";
	echo "In FreshRSS enable API access and the FreshRSSMCP system extension. Then open the settings menu → Connect MCP to check the connection.\n";
} catch (Throwable $error) {
	fwrite(STDERR, "Installation failed: " . $error->getMessage() . "\n");
	exit(1);
}
