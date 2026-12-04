<?php

declare(strict_types=1);

// Einstiegspunkt: Bootstrap → Kernel → Ausgabe, danach die Arbeit nach der Antwort (Http\AfterResponse, etwa
// Code-Mails). Die Routen stehen in app/routes.php.

// Fehlermeldungen gehören ins Protokoll, nicht in die Antwort (Pfade, SQL).
ini_set('display_errors', '0');

require __DIR__ . '/app/bootstrap.php';

use Tokenlore\Http\AfterResponse;
use Tokenlore\Http\Kernel;
use Tokenlore\Http\Request;

$start = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
$request = Request::fromGlobals();
$kernel = new Kernel(require __DIR__ . '/app/routes.php');
AfterResponse::forRuntime()->emit($kernel->handle($request), $request->method !== 'HEAD', $start);
