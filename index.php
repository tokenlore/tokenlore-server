<?php

declare(strict_types=1);

// Entry point: check of the installation → bootstrap → kernel → output, then the work after the response
// (Http\AfterResponse, such as code mails). The routes are in app/routes.php.

// Error messages belong in the log, not in the response (paths, SQL).
ini_set('display_errors', '0');

// Before anything else: are all files of the package list there and unchanged (install-check.php)? If not, an update is
// in progress, and every request gets 503 "Update läuft" without loading app/ or touching the database. If
// install-check.php itself is missing or half uploaded, the same applies in brief form (bilingual, without a file list).
$check = __DIR__ . '/install-check.php';
// Output buffer around the loading: a half file can output text (a truncated "<?php" is text to PHP) that
// would otherwise stand before the JSON. ob_start() works with output_buffering=0 too. The file ends without a line break on
// the last brace of the class, so that even the lack of this one character is a parse error.
ob_start();
try {
    if (!is_file($check)) {
        throw new RuntimeException('install-check.php missing');
    }
    require_once $check;
    // A file that is empty or breaks off in the header comment is valid PHP without the class; only if it breaks off in the
    // middle of the code is there a parse error. Both mean: half uploaded.
    if (!class_exists(\Tokenlore\InstallCheck::class, false)) {
        throw new RuntimeException('install-check.php incomplete');
    }
    ob_end_clean();
} catch (Throwable) {
    ob_end_clean();
    http_response_code(503);
    header('Retry-After: 5');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'");
    // Path like InstallCheck::routePath and Http\Request (a test keeps them equal): JSON only for /healthz and /api/….
    $uri = is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/';
    if (preg_match('#^[A-Za-z][A-Za-z0-9+.-]*://[^/?\#]*#', $uri, $m) === 1) {
        $uri = substr($uri, strlen($m[0]));
    }
    $rawPath = explode('?', explode('#', $uri, 2)[0], 2)[0];
    if ($rawPath === '' || $rawPath[0] !== '/') {
        $rawPath = '/' . $rawPath;
    }
    $script = is_string($_SERVER['SCRIPT_NAME'] ?? null) && $_SERVER['SCRIPT_NAME'] !== '' ? $_SERVER['SCRIPT_NAME'] : '/index.php';
    if ($script[0] !== '/') {
        $script = '/' . $script;
    }
    // Segment by segment like InstallCheck::routePath: a %2F in the prefix separates nothing.
    $decoded = array_map('rawurldecode', explode('/', $rawPath));
    $scriptSegs = explode('/', $script);
    $baseSegs = array_slice($scriptSegs, 0, -1);
    if ($decoded === $scriptSegs || (count($decoded) > count($scriptSegs) && array_slice($decoded, 0, count($scriptSegs)) === $scriptSegs)) {
        $skip = count($scriptSegs);
    } elseif (count($baseSegs) > 1 && array_slice($decoded, 0, count($baseSegs)) === $baseSegs) {
        $skip = count($baseSegs);
    } else {
        $skip = 1;
    }
    $path = '/' . implode('/', array_slice($decoded, $skip));
    if ($path === '/healthz' || str_starts_with($path, '/api/')) {
        header('Content-Type: application/json');
        echo '{"error":"Update in progress","code":"update_in_progress"}', "\n";
    } else {
        header('Content-Type: text/html; charset=utf-8');
        echo "<!doctype html>\n<html>\n<head>\n<meta charset=\"utf-8\">\n<meta http-equiv=\"refresh\" content=\"5\">\n",
            "<meta name=\"robots\" content=\"noindex, nofollow\">\n<title>tokenlore: Update</title>\n</head>\n<body>\n",
            "<h1 lang=\"de\">Update läuft</h1>\n<p lang=\"de\">Die Datei install-check.php ist noch nicht ganz hochgeladen. Diese Seite lädt sich von selbst neu.</p>\n",
            "<h1 lang=\"en\">Update in progress</h1>\n<p lang=\"en\">The file install-check.php is not fully uploaded yet. This page reloads on its own.</p>\n",
            "</body>\n</html>\n";
    }
    exit;
}
$installCheck = \Tokenlore\InstallCheck::run(__DIR__);
if ($installCheck['problems'] !== []) {
    \Tokenlore\InstallCheck::emit(
        \Tokenlore\InstallCheck::response($installCheck['problems'], $_SERVER, $_GET, $_COOKIE),
        ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD',
    );
    exit;
}
unset($check, $installCheck);

require __DIR__ . '/app/bootstrap.php';

use Tokenlore\Http\AfterResponse;
use Tokenlore\Http\Kernel;
use Tokenlore\Http\Request;

$request = Request::fromGlobals();
$kernel = new Kernel(require __DIR__ . '/app/routes.php');
AfterResponse::forRuntime()->emit($kernel->handle($request), $request->method !== 'HEAD');
