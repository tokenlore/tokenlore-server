<?php

declare(strict_types=1);

namespace Tokenlore\Handlers;

use Tokenlore\Audit;
use Tokenlore\Auth\AuthError;
use Tokenlore\Http\Middleware;
use Tokenlore\Http\ErrorCode;
use Tokenlore\Http\Request;
use Tokenlore\Http\Response;
use Tokenlore\Http\Router;
use Tokenlore\Setup\Recovery;
use Tokenlore\Setup\RecoveryBusy;
use Tokenlore\Setup\RecoveryDenied;
use Tokenlore\Team\Members;

// Notfall-Zugang ohne Anmeldung: POST /api/recovery/start, /api/recovery/check {"code"} (Datei prüfen, verbraucht nichts)
// und /api/recovery/finish {"code", "username", "password"}; username nimmt Benutzername oder E-Mail-Adresse
// (siehe Setup\Recovery), die Antwort nennt das Konto: {"username", "email"} (email null ohne Adresse). Alle mit einer Grenze je IP (limitIp('recovery'): Rate wie die Anmeldung, aber ein eigener Topf, damit Recovery-Spam
// die Anmeldung nicht sperrt und umgekehrt), die vor jeder Arbeit greift.
// Kein CSRF-Token: es gibt keine Sitzung, und check und finish verlangen application/json (fremde Seiten können das
// nicht ohne CORS-Vorabfrage senden); der eigentliche Nachweis ist ohnehin die Datei im Datenordner.
// Start, bestandene Prüfung, Abschluss und Ablehnung stehen im Sicherheitsprotokoll, nie mit Code, Name oder Passwort.
final class RecoveryHandlers
{
    private function __construct(private readonly Recovery $recovery, private readonly Audit $audit)
    {
    }

    /** @param Audit|null $audit Sicherheitsprotokoll (Standard: error_log) */
    public static function register(Router $router, Middleware $mw, Recovery $recovery, ?Audit $audit = null): void
    {
        $h = new self($recovery, $audit ?? new Audit());
        // start hat keinen Rumpf (die Webseite sendet auch keinen Content-Type).
        $router->add('POST', '/api/recovery/start', Middleware::chain($h->start(...), $mw->limitIp('recovery'), $mw->maxBody(4096)));
        $router->add('POST', '/api/recovery/check', Middleware::chain($h->check(...), $mw->limitIp('recovery'), $mw->jsonOnly(), $mw->maxBody(4096)));
        $router->add('POST', '/api/recovery/finish', Middleware::chain($h->finish(...), $mw->limitIp('recovery'), $mw->jsonOnly(), $mw->maxBody(4096)));
    }

    private function start(Request $r): Response
    {
        try {
            $s = $this->recovery->start();
        } catch (RecoveryBusy $e) {
            // Alle Plätze belegt, keiner alt genug: der Code eines Berechtigten wird nicht verdrängt. Bewusst nicht im
            // Sicherheitsprotokoll: Ein verteilter Angreifer (der Fall hier) bestimmte sonst die Zahl der Zeilen, und die
            // Ratengrenze je IP begrenzt nur die einzelne Adresse. Die 429-Antwort selbst zeigt den Zustand.
            return ErrorCode::response(429, 'recovery_busy')->withHeader('Retry-After', (string) $e->retryAfter);
        }
        $this->audit->request($r, 'recovery_started', null);
        return Response::json(200, ['code' => $s['code'], 'file' => Recovery::FILE, 'expires_at' => Members::iso($s['expires_at'])]);
    }

    private function check(Request $r): Response
    {
        $req = StrictJson::strings($r->body, ['code']);
        if ($req === null) {
            return ErrorCode::response(400, 'bad_request');
        }
        try {
            $this->recovery->check($req['code']);
        } catch (RecoveryDenied) {
            $this->audit->request($r, 'recovery_rejected', null);
            return ErrorCode::response(403, 'recovery_denied');
        }
        $this->audit->request($r, 'recovery_checked', null);
        return Response::empty();
    }

    private function finish(Request $r): Response
    {
        $req = StrictJson::strings($r->body, ['code', 'username', 'password']);
        if ($req === null) {
            return ErrorCode::response(400, 'bad_request');
        }
        if (trim($req['username']) === '') {
            return ErrorCode::response(400, 'username_missing', ['path' => 'username']);
        }
        try {
            $account = $this->recovery->finish($req['code'], $req['username'], $req['password']);
        } catch (RecoveryDenied $e) {
            $this->audit->request($r, 'recovery_rejected', null);
            return ErrorCode::response(403, 'recovery_denied');
        } catch (AuthError $e) {
            return match ($e->reason) {
                AuthError::PASSWORD_TOO_SHORT => $e->response(400, ['path' => 'password']),
                AuthError::UNKNOWN_USER => $e->response(400, ['path' => 'username']),
                default => throw $e,
            };
        }
        $this->audit->request($r, 'recovery_completed', null, ['account' => $account['id']]);
        // Name und Adresse erst nach bestandener Dateiprüfung: wer so weit kommt, hat Zugriff auf den Datenordner.
        return Response::json(200, ['username' => $account['username'], 'email' => $account['email']]);
    }
}
