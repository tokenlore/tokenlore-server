<?php

declare(strict_types=1);

// Einstiegspunkt: Prüfung der Installation → Bootstrap → Kernel → Ausgabe, danach die Arbeit nach der Antwort
// (Http\AfterResponse, etwa Code-Mails). Die Routen stehen in app/routes.php.

// Fehlermeldungen gehören ins Protokoll, nicht in die Antwort (Pfade, SQL).
ini_set('display_errors', '0');

// Vor allem anderen: Sind alle Dateien der Packliste da und unverändert (install-check.php)? Sonst läuft gerade ein
// Update, und jede Anfrage bekommt 503 „Update läuft“, ohne dass app/ geladen oder die Datenbank angefasst wird. Fehlt
// install-check.php selbst oder ist sie halb hochgeladen, gilt dasselbe in knapper Form (zweisprachig, ohne Dateiliste).
$check = __DIR__ . '/install-check.php';
// Ausgabepuffer um das Laden: Eine halbe Datei kann Text ausgeben (ein abgeschnittenes „<?php“ ist für PHP Text), der
// sonst vor dem JSON stünde. ob_start() greift auch bei output_buffering=0. Die Datei endet ohne Zeilenumbruch auf der
// letzten Klammer der Klasse, damit schon das Fehlen dieses einen Zeichens ein Parse-Fehler ist.
ob_start();
try {
    if (!is_file($check)) {
        throw new RuntimeException('install-check.php missing');
    }
    require_once $check;
    // Eine leere oder im Kopfkommentar abgebrochene Datei ist gültiges PHP ohne die Klasse; erst bricht sie mitten im
    // Code ab, gibt es einen Parse-Fehler. Beides heißt: halb hochgeladen.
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
    // Pfad wie InstallCheck::routePath und Http\Request (ein Test hält sie gleich): JSON nur für /healthz und /api/….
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
    // Segmentweise wie InstallCheck::routePath: ein %2F im Präfix trennt nichts.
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

$start = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
$request = Request::fromGlobals();
$kernel = new Kernel(require __DIR__ . '/app/routes.php');
AfterResponse::forRuntime()->emit($kernel->handle($request), $request->method !== 'HEAD', $start);
