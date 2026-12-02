<?php
declare(strict_types=1);

use FreshRSSMCP\OAuth;
use FreshRSSMCP\Site;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

function makeDirectory(string $path): void {
	if (!is_dir($path) && !mkdir($path, 0755, true) && !is_dir($path)) {
		throw new RuntimeException("Cannot create directory: $path");
	}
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
	if (is_link($discoveryFile) || (file_exists($discoveryFile) && file_get_contents($discoveryFile) !== $document)) {
		throw new RuntimeException("Another discovery document exists at $discoveryFile. Inspect it before installing.");
	}
	$extensions = THIRDPARTY_EXTENSIONS_PATH;
	if (!is_dir($extensions) || !is_writable($extensions)) {
		throw new RuntimeException("The extension directory must be writable by the installer: $extensions");
	}
	$lock = fopen($extensions . '/.freshrss-mcp-install.lock', 'c');
	if (!$lock || !flock($lock, LOCK_EX)) { throw new RuntimeException('Cannot acquire the extension installation lock.'); }
	$dest = $extensions . '/xExtension-FreshRSSMCP';
	$backup = $extensions . '/.freshrss-mcp-previous';
	if (is_dir($backup) && !file_exists($dest)) {
		if (!is_file("$backup/site.json") || !rename($backup, $dest)) { throw new RuntimeException('Cannot restore previous installation.'); }
	}
	if (is_link($dest) || (file_exists($dest) && !is_file("$dest/site.json"))) {
		throw new RuntimeException("Unmanaged extension already exists at $dest.");
	}
	makeDirectory(dirname($discoveryFile));
	$staging = $extensions . '/.freshrss-mcp-stage-' . bin2hex(random_bytes(6));
	try {
		copyBundle(__DIR__ . '/xExtension-FreshRSSMCP', $staging);
		writePublicFile("$staging/site.json", jsonFile(['public_url' => $site->base]));
		// A read-only mount containing the right discovery document is also supported.
		if (!is_file($discoveryFile)) { writePublicFile($discoveryFile, $document); }
		if (is_dir($backup)) {
			if (!is_file("$backup/site.json")) { throw new RuntimeException("Unmanaged backup directory: $backup"); }
			removeTree($backup);
		}
		if (is_dir($dest) && !rename($dest, $backup)) { throw new RuntimeException('Cannot stage previous installation.'); }
		if (!rename($staging, $dest)) {
			if (is_dir($backup)) { rename($backup, $dest); }
			throw new RuntimeException('Cannot activate extension files.');
		}
		if (is_dir($backup)) { removeTree($backup); }
	} finally {
		if (is_dir($staging)) { removeTree($staging); }
	}
	echo "Installed FreshRSS-MCP in $dest\nOAuth discovery file: $discoveryFile\n";
	echo "Public discovery URL: {$site->discoveryUrl}\nMCP URL: {$site->resource}\n";
	echo "In FreshRSS enable API access and the FreshRSSMCP system extension. Then open Settings → ChatGPT / MCP to check the connection.\n";
} catch (Throwable $error) {
	fwrite(STDERR, "Installation failed: " . $error->getMessage() . "\n");
	exit(1);
}
