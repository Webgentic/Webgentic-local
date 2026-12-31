<?php

declare(strict_types=1);

/**
 * The only web entry point.
 *
 * The web server serves only this file and the static assets beside it. The application
 * code, the configuration, the database and the staging copies all sit outside the document
 * root. The Apache and nginx configs in `server/` add a second layer that refuses `.git`,
 * Composer manifests and Markdown files, and tests/Security/ServerConfigTest.php checks that
 * those rules refuse the paths.
 */

use Webgentic\Local\Bridge\AgentClient;
use Webgentic\Local\Bridge\Endpoint;
use Webgentic\Local\Http\Assets;
use Webgentic\Local\Http\Kernel;
use Webgentic\Local\Http\OldAddress;
use Webgentic\Local\Http\Request;
use Webgentic\Local\Http\Response;
use Webgentic\Local\Support\Config;

// Errors are logged, never shown.
ini_set('display_errors', '0');
ini_set('log_errors', '1');

// Said here, in words an older PHP can read, or the page would be blank.
if (PHP_VERSION_ID < 80200) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Webgentic Local needs PHP 8.3 or newer. This address is served by an older one. On the server, run: php bin/wgl doctor';

    return;
}

require dirname(__DIR__) . '/src/autoload.php';

// The web tier reads its own small file (see Config::WEB_KEYS). The full configuration holds
// the pepper and the CMS secret, and the web user cannot read it.
$configPath = getenv('WGL_WEB_CONFIG') ?: '/etc/webgentic-local/web.php';

try {
    $config = Config::fromFile($configPath);
} catch (Throwable $e) {
    error_log('[webgentic-local] config: ' . $e->getMessage());
    // No configuration means the installer has not run yet. The page names the command and
    // says nothing about the filesystem.
    (new Response(
        503,
        '<!doctype html><title>Webgentic Local</title>'
        . '<p>This install is not configured yet. On the server, run: '
        . '<code>php bin/wgl install</code></p>',
        ['Content-Type' => 'text/html; charset=utf-8']
    ))->send();

    return;
}

// Serve the static assets from here when the web server does not. The shipped server
// configs serve them directly, but `php -S` has no such configuration. dock.js is the drawer
// for the website's own pages: a <script> from another origin needs no CORS header.
$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$oldUrl = (string) $config->get('old_base_url', '');

// Moved from an address of its own: its interface page sends a person on to the new one.
$onward = OldAddress::redirect((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), $uri, (string) $config->get('base_path', ''), (string) $config->get('base_url', ''), $oldUrl);

if ($onward !== null) {
    header('Cache-Control: no-store');
    header('Location: ' . $onward, true, 302);

    return;
}

$basePath = OldAddress::basePath($uri, (string) $config->get('base_path', ''), $oldUrl);
$relative = $basePath !== '' && str_starts_with($path, $basePath)
    ? substr($path, strlen($basePath))
    : $path;

// Only the names in Assets are served.
$asset = Assets::named($relative);

if ($asset !== null) {
    $file = __DIR__ . '/assets/' . $asset;

    if (is_file($file)) {
        $font = str_ends_with($asset, '.woff2');
        $script = str_ends_with($asset, '.js');
        header('Content-Type: ' . ($font ? 'font/woff2' : ($script ? 'application/javascript' : 'text/css') . '; charset=utf-8'));
        // The typeface never changes under its name; a script or a style may with every update.
        header('Cache-Control: ' . ($font ? 'public, max-age=2592000' : 'no-cache'));
        header('X-Content-Type-Options: nosniff');
        readfile($file);

        return;
    }
}

try {
    $endpoint = Endpoint::fromConfig($config);
} catch (Throwable $e) {
    error_log('[webgentic-local] bridge config: ' . $e->getMessage());
    Response::json([
        'error' => 'misconfigured',
        'message' => 'The connection to the agent service is not configured. Run: php bin/wgl doctor',
    ], 503)->send();

    return;
}

$kernel = new Kernel($config, new AgentClient($endpoint));

$body = '';

if (in_array(strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')), ['POST', 'PUT', 'PATCH'], true)) {
    $body = (string) file_get_contents('php://input', false, null, 0, Kernel::bodyLimit((string) ($_SERVER['REQUEST_URI'] ?? '')));
}

// $_FILES carries an uploaded piece of an attached file. Request keeps only the files PHP
// itself received, and the kernel reads one and deletes it at once: this tier never keeps a file.
$kernel->handle(Request::fromGlobals($_SERVER, $body, $basePath, $_FILES))->send();
