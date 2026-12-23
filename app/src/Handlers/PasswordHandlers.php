<?php

declare(strict_types=1);

namespace Tokenlore\Handlers;

use Tokenlore\Audit;
use Tokenlore\Auth\AuthError;
use Tokenlore\Auth\Sessions;
use Tokenlore\Config\ServerSettings;
use Tokenlore\Email\AddressError;
use Tokenlore\Email\PasswordReset;
use Tokenlore\Http\ErrorCode;
use Tokenlore\Http\Middleware;
use Tokenlore\Http\PageText;
use Tokenlore\Http\Request;
use Tokenlore\Http\Response;
use Tokenlore\Http\Router;
use Tokenlore\Http\SessionCookie;
use Tokenlore\Mail\MailText;

// „Passwort vergessen?“ auf der Anmeldeseite, ohne Anmeldung (Email\PasswordReset):
//   POST /api/password/forgot  {"email", "lang"}                     → 200 {"ok":true}, immer, egal ob es die Adresse gibt
//   POST /api/password/check   {"email", "code"}                     → 204, wenn der Code stimmt; verbraucht ihn nicht
//   POST /api/password/reset   {"email", "code", "password", "lang"} → 204 mit Sitzungs-Cookie (angemeldet)
// forgot verschickt den Code erst nach der Antwort (Http\AfterResponse) und hängt auch ohne Mail eine (leere) Arbeit
// an, damit jede Antwort gleich lange dauert; darum antwortet es mit Inhalt statt 204 (Response::withAfter). check (Schritt „Code prüfen“ vor dem Feld fürs neue Passwort) antwortet
// wie reset mit 400 email_code_wrong; ein falscher Code zählt auch dort als Fehlversuch. reset: 400 password_too_short (path password), 400 email_code_wrong
// (path code) für unbekannte Adresse und falschen oder abgelaufenen Code gleich, ohne Zahl der Versuche.
// Alle drei Routen teilen eine eigene Grenze je IP (limitIp('forgot'), Rate wie die Anmeldung). Kein CSRF-Token: es gibt
// keine Sitzung, und alle verlangen application/json. lang: Sprache der Mails (de, en); fehlt sie, PageText::lang.
// Ins Sicherheitsprotokoll kommen nur IDs, nie Adressen, Codes oder Passwörter. Die Mails nennen nur die gespeicherte
// öffentliche Adresse, nie Host oder X-Forwarded-Host (M5, „password reset poisoning“).
final class PasswordHandlers
{
    private const MAX_BODY = 4096;

    private function __construct(
        private readonly PasswordReset $reset,
        private readonly ServerSettings $settings,
        private readonly Audit $audit,
    ) {
    }

    /** @param Audit|null $audit Sicherheitsprotokoll (Standard: error_log) */
    public static function register(Router $router, Middleware $mw, PasswordReset $reset, ServerSettings $settings, ?Audit $audit = null): void
    {
        $h = new self($reset, $settings, $audit ?? new Audit());
        $public = static fn(callable $handler): callable => Middleware::chain($handler, $mw->limitIp('forgot'), $mw->jsonOnly(), $mw->maxBody(self::MAX_BODY));
        $router->add('POST', '/api/password/forgot', $public($h->forgot(...)));
        $router->add('POST', '/api/password/check', $public($h->checkCode(...)));
        $router->add('POST', '/api/password/reset', $public($h->resetPassword(...)));
    }

    private function checkCode(Request $r): Response
    {
        $req = StrictJson::strings($r->body, ['email', 'code']);
        if ($req === null) {
            return ErrorCode::response(400, 'bad_request');
        }
        try {
            $this->reset->check($req['email'], $req['code']);
        } catch (AddressError $e) {
            $this->audit->request($r, 'password_code_wrong', null);
            return $e->response(400, ['path' => 'code']);
        }
        // Ohne Konto wie password_code_requested: Das Protokoll soll nicht verraten, wessen Code gerade geprüft wird.
        $this->audit->request($r, 'password_code_checked', null);
        return Response::empty();
    }

    private function forgot(Request $r): Response
    {
        $req = StrictJson::strings($r->body, ['email', 'lang']);
        $lang = $req === null ? null : self::lang($r, $req['lang']);
        if ($req === null || $lang === null) {
            return ErrorCode::response(400, 'bad_request');
        }
        try {
            $send = $this->reset->request($req['email'], $lang, $this->server());
        } catch (AddressError $e) {
            return $e->response(400, ['path' => 'email']);
        }
        // Für jede Adresse gleich, ohne Konto: das Protokoll soll nicht verraten, wem ein Code ging.
        $this->audit->request($r, 'password_code_requested', null);
        $audit = $this->audit;
        return Response::json(200, ['ok' => true])->withAfter(static function () use ($send, $audit, $r): void {
            $kind = $send();
            if ($kind !== null) {
                $audit->request($r, 'password_code_failed', null, ['kind' => $kind]);
            }
        });
    }

    private function resetPassword(Request $r): Response
    {
        $req = StrictJson::strings($r->body, ['email', 'code', 'password', 'lang']);
        $lang = $req === null ? null : self::lang($r, $req['lang']);
        if ($req === null || $lang === null) {
            return ErrorCode::response(400, 'bad_request');
        }
        try {
            $s = $this->reset->redeem($req['email'], $req['code'], $req['password'], $lang, $this->server(), $r->header('user-agent'));
        } catch (AuthError $e) {
            return $e->reason === AuthError::PASSWORD_TOO_SHORT ? $e->response(400, ['path' => 'password']) : throw $e;
        } catch (AddressError $e) {
            $this->audit->request($r, 'password_code_wrong', null);
            return $e->response(400, ['path' => 'code']);
        }
        $this->audit->request($r, 'password_reset', $s['uid']);
        return SessionCookie::set(Response::empty(), $r, $s['token'], Sessions::TTL);
    }

    /** Sprache aus dem Rumpf; leer: nach der Anfrage (PageText::lang); unbekannt: null (400). */
    private static function lang(Request $r, string $field): ?string
    {
        if ($field === '') {
            return PageText::lang($r);
        }
        return in_array($field, MailText::LANGS, true) ? $field : null;
    }

    /**
     * Serveradresse für die Mails: nur die gespeicherte; ohne sie null (die Mails nennen dann keine). Anders als bei den
     * Wegen mit Anmeldung (BaseUrl::effective) nicht die erkannte: Host und X-Forwarded-Host bestimmt hier jeder Fremde,
     * und eine Code-Mail mit seiner Adresse lockt den Kontoinhaber auf seine Seite.
     */
    private function server(): ?string
    {
        return $this->settings->publicUrl();
    }
}
