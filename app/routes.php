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

// Verdrahtung der Routen. index.php übergibt diese Funktion an den Kern; sie läuft einmal je Anfrage, bevor
// verteilt wird: Dienste bauen, dann die register-Methoden der Handler aufrufen. /healthz liefert der Kern
// selbst, ohne Datenbank. $installDir, $audit, $setupFetch und $mailTransport setzen nur Tests (Installation im
// Temp-Ordner, Protokoll-Fake, Abrufer für die Selbstprüfungen der Einrichtung, Versandweg für Mails).
//
// mail.local.php liest nur, wer Mail braucht (Mail\Mailer liest sie beim ersten Bedarf): Eine fehlende oder kaputte
// Datei hält Anmelden, Koppeln und Lieferungen nie auf. Die Pflicht (Email\Duty: Mailversand eingerichtet, bestätigte
// Adresse) prüft die Middleware bei Endpunkten mit Sitzung; die Routen ohne Sitzung berührt sie nicht.
//
// Ohne Datenbank oder ohne Konto fehlt die Einrichtung: die API antwortet 503, Seiten zeigen die Einrichtung. Eine
// Datenbank vom Stand vor dem Plugin-Archiv bekommt statt Fehlern eine Seite mit den Schritten zum Neueinrichten.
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
        // Stand vor dem Plugin-Archiv: nichts umstellen, nur die Schritte zeigen.
        if ($migrator->isPreArchive()) {
            $db->close();
            OldDatabaseHandlers::register($router);
            return;
        }
        $migrator->migrate();
    }

    if ($db === null || (int) $db->pdo()->query('select exists (select 1 from users)')->fetchColumn() === 0) {
        // Rückfall für /api/-Pfade jenseits der Platzhalter der Einrichtung.
        $router->apiFallback(static fn(): Response => Response::error(503, Setup::NOT_READY));
        // Die Einrichtung öffnet die Datenbank selbst (und benennt eine ohne Konto um, unter Windows nur ohne
        // offene Verbindung).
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
    // Code-Mails gehen nach der Antwort raus (Http\AfterResponse); ohne fastcgi_finish_request und
    // litespeed_finish_request bricht SMTP dort nach AfterResponse::MAIL_SECONDS ab, damit die Anfrage nicht länger
    // dauert als ihre feste Wartezeit. mail() gibt es dann nicht (Mail\MailFile::load).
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

    // Team-Verwaltung mit denselben Instanzen wie die Middleware (Uhr: Standard, wie dort).
    AdminHandlers::register($router, $mw, $db, $users, $settings, $mailer, null, $audit, null, $addresses->confirmed(...));
    // Team-Seite zum Lesen für den Admin und Mitglieder mit Team-Übersicht.
    TeamHandlers::register($router, $mw, $db);
    // Einladungslinks und „Passwort vergessen?“: ohne Anmeldung erreichbar, je mit eigener Grenze je IP.
    LinkHandlers::register($router, $mw, new Links($db), $audit);
    PasswordHandlers::register($router, $mw, new PasswordReset($db, $codeMailer), $settings, $audit);
    // Notfall-Zugang: ohne Anmeldung erreichbar, nur mit der Login-Grenze je IP.
    RecoveryHandlers::register($router, $mw, new Recovery($db, $paths), $audit);

    // Als Letztes: die Webseite für alle übrigen Pfade außerhalb von /api/.
    WebHandlers::register($router, $installDir, $settings->publicUrl());
};
