<?php

declare(strict_types=1);

use Tokenlore\Audit;
use Tokenlore\Auth\Sessions;
use Tokenlore\Auth\Users;
use Tokenlore\Config\Paths;
use Tokenlore\Config\ServerSettings;
use Tokenlore\Db\Database;
use Tokenlore\Db\Migrator;
use Tokenlore\Devices\Devices;
use Tokenlore\Devices\Pairing;
use Tokenlore\Email\Addresses;
use Tokenlore\Email\Duty;
use Tokenlore\Email\PasswordReset;
use Tokenlore\Handlers\AdminHandlers;
use Tokenlore\Handlers\PluginHandlers;
use Tokenlore\Handlers\AuthHandlers;
use Tokenlore\Handlers\DeviceHandlers;
use Tokenlore\Handlers\EmailHandlers;
use Tokenlore\Handlers\IngestHandlers;
use Tokenlore\Handlers\LinkHandlers;
use Tokenlore\Handlers\ManageHandlers;
use Tokenlore\Handlers\OldDatabaseHandlers;
use Tokenlore\Handlers\PasswordHandlers;
use Tokenlore\Handlers\RecoveryHandlers;
use Tokenlore\Handlers\SetupHandlers;
use Tokenlore\Handlers\StatsHandlers;
use Tokenlore\Handlers\TeamHandlers;
use Tokenlore\Handlers\WebHandlers;
use Tokenlore\Http\AfterResponse;
use Tokenlore\Http\Middleware;
use Tokenlore\Http\Request;
use Tokenlore\Http\Response;
use Tokenlore\Http\Router;
use Tokenlore\Mail\Mailer;
use Tokenlore\RateLimit\Limiter;
use Tokenlore\Setup\Recovery;
use Tokenlore\Setup\Setup;
use Tokenlore\Stats\Stats;
use Tokenlore\Team\Links;
use Tokenlore\Util\ServerVersion;

// Wiring of the routes. index.php hands this function to the kernel; it runs once per request, before
// dispatching: build the services, then call the register methods of the handlers. /healthz is served by the kernel
// itself, without a database. $installDir, $audit, $setupFetch and $mailTransport are only set by tests (installation in
// a temp folder, log fake, fetcher for the setup self-checks, delivery path for mail).
//
// Only whoever needs mail reads mail.local.php (Mail\Mailer reads it at the first need): a missing or broken
// file never holds up sign-in, pairing and deliveries. The duty (Email\Duty: mail sending set up, confirmed
// address) is checked by the middleware at endpoints with a session; the routes without a session are untouched by it.
//
// Without a database or without an account the setup is missing: the API answers 503, pages show the setup. A
// database from before the plugin archive gets a page with the steps to set up again instead of errors.
return static function (
    Router $router,
    Request $request,
    ?string $installDir = null,
    ?Audit $audit = null,
    ?callable $setupFetch = null,
    ?callable $mailTransport = null,
): void {
    $installDir ??= dirname(__DIR__);
    $audit ??= new Audit();
    $paths = Paths::fromInstallDir($installDir);

    $file = $paths->databaseFile();
    $db = $file === null ? null : Database::open($file);
    if ($db !== null) {
        $migrator = new Migrator($db, $paths);
        // State from before the plugin archive: migrate nothing, only show the steps.
        if ($migrator->isPreArchive()) {
            $db->close();
            OldDatabaseHandlers::register($router);
            return;
        }
        $migrator->migrate();
    }

    if ($db === null || (int) $db->pdo()->query('select exists (select 1 from users)')->fetchColumn() === 0) {
        // Fallback for /api/ paths beyond the setup placeholders.
        $router->apiFallback(static fn(): Response => Response::error(503, Setup::NOT_READY));
        // The setup opens the database itself (and renames one without an account, on Windows only without an
        // open connection).
        $db?->close();
        SetupHandlers::register($router, $paths, $setupFetch);
        return;
    }

    $nowMs = static fn(): int => (int) floor(microtime(true) * 1000);
    $settings = ServerSettings::load($db);
    $limiter = new Limiter($db, $nowMs);
    $sessions = new Sessions($db);
    $users = new Users($db);
    $pairing = new Pairing($db);
    $devices = new Devices($db);
    $mailer = new Mailer($paths, $db, $mailTransport);
    // Code mails go out after the response (Http\AfterResponse); without fastcgi_finish_request and
    // litespeed_finish_request SMTP aborts there after AfterResponse::MAIL_SECONDS so that the request does not last
    // longer than its fixed wait time. mail() is then not available (Mail\MailFile::load).
    $codeMailer = $mailTransport !== null || AfterResponse::canFinishEarly()
        ? $mailer
        : new Mailer($paths, $db, Mailer::transportsWithin(AfterResponse::MAIL_SECONDS));
    $addresses = new Addresses($db, $codeMailer);
    $duty = new Duty($mailer, $addresses);
    $mw = new Middleware($sessions, $limiter, null, $settings->trustProxy(), $duty->of(...));

    AuthHandlers::register($router, $mw, $sessions, $users, null, $audit, ServerVersion::read($installDir), new Stats($db), $duty);
    EmailHandlers::register($router, $mw, $addresses, $sessions, $settings, null, $audit);
    DeviceHandlers::register($router, $mw, $pairing, $devices, $settings, null, $audit);
    PluginHandlers::register($router, $mw, $pairing, $settings, null, $audit);
    IngestHandlers::register($router, $mw, $db, $limiter, $nowMs, $audit);
    StatsHandlers::register($router, $mw, $db);
    ManageHandlers::register($router, $mw, $db, $audit);

    // Team administration with the same instances as the middleware (clock: default, as there).
    AdminHandlers::register($router, $mw, $db, $users, $settings, $mailer, null, $audit, null, $addresses->confirmed(...));
    // Team page to read for the admin and members with team overview.
    TeamHandlers::register($router, $mw, $db);
    // Invitation links and "Passwort vergessen?": reachable without sign-in, each with its own limit per IP.
    LinkHandlers::register($router, $mw, new Links($db), $audit);
    PasswordHandlers::register($router, $mw, new PasswordReset($db, $codeMailer), $settings, $audit);
    // Emergency access: reachable without sign-in, only with the login limit per IP.
    RecoveryHandlers::register($router, $mw, new Recovery($db, $paths), $audit);

    // Last: the website for all remaining paths outside /api/.
    WebHandlers::register($router, $installDir, $settings->publicUrl());
};
