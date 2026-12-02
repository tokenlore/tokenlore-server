<?php

declare(strict_types=1);

namespace Tokenlore\Handlers;

use Tokenlore\Audit;
use Tokenlore\Auth\AuthError;
use Tokenlore\Auth\Sessions;
use Tokenlore\Http\Middleware;
use Tokenlore\Http\ErrorCode;
use Tokenlore\Http\Request;
use Tokenlore\Http\Response;
use Tokenlore\Http\Router;
use Tokenlore\Http\SessionCookie;
use Tokenlore\Team\LinkError;
use Tokenlore\Team\Links;

// Seite eines Links zum Einladen oder Zurücksetzen, ohne Anmeldung (Team\Links):
//   POST /api/link         {"token"}                              → 200 {"kind", "name"}
//   POST /api/link/redeem  {"token", "code", "username", "password"} → 204 mit Sitzungs-Cookie (angemeldet)
// Das Token steht nur im Rumpf, nie in Pfad oder Abfrage, damit es nicht in Server-Logs landet (die Webseite trägt es
// im Fragment #/link/<token>, das der Browser nicht sendet). Jeder ungültige oder unbekannte Link: 404 mit derselben
// Meldung. Beide Routen haben eine eigene Grenze je IP (limitIp('link'), Rate wie die Anmeldung); dazu gilt ein Link nach
// Links::MAX_FAILURES falschen Codes nicht mehr.
// Kein CSRF-Token: es gibt keine Sitzung, und beide verlangen application/json (fremde Seiten können das nicht ohne
// CORS-Vorabfrage senden). Ins Sicherheitsprotokoll kommen nur IDs, nie Token, Code, Notiz, Name oder Passwort.
final class LinkHandlers
{
    private function __construct(private readonly Links $links, private readonly Audit $audit)
    {
    }

    /** @param Audit|null $audit Sicherheitsprotokoll (Standard: error_log) */
    public static function register(Router $router, Middleware $mw, Links $links, ?Audit $audit = null): void
    {
        $h = new self($links, $audit ?? new Audit());
        $router->add('POST', '/api/link', Middleware::chain($h->check(...), $mw->limitIp('link'), $mw->jsonOnly(), $mw->maxBody(4096)));
        $router->add('POST', '/api/link/redeem', Middleware::chain($h->redeem(...), $mw->limitIp('link'), $mw->jsonOnly(), $mw->maxBody(4096)));
    }

    private function check(Request $r): Response
    {
        $req = StrictJson::strings($r->body, ['token']);
        if ($req === null) {
            return self::badRequest();
        }
        try {
            return Response::json(200, $this->links->check($req['token']));
        } catch (LinkError $e) {
            return self::linkError($e);
        }
    }

    private function redeem(Request $r): Response
    {
        $req = StrictJson::strings($r->body, ['token', 'code', 'username', 'password']);
        if ($req === null) {
            return self::badRequest();
        }
        try {
            $s = $this->links->redeem($req['token'], $req['code'], $req['username'], $req['password'], $r->header('user-agent'));
        } catch (LinkError $e) {
            if ($e->reason === LinkError::WRONG_CODE) {
                $this->audit->request($r, 'link_wrong_code', null, ['link' => (int) $e->linkId]);
            }
            return self::linkError($e);
        } catch (AuthError $e) {
            return match ($e->reason) {
                AuthError::INVALID_USERNAME => $e->response(400, ['path' => 'username']),
                AuthError::USERNAME_TAKEN => $e->response(409, ['path' => 'username']),
                AuthError::PASSWORD_TOO_SHORT => $e->response(400, ['path' => 'password']),
                default => throw $e,
            };
        }
        $this->audit->request($r, 'link_redeemed', $s['uid'], ['kind' => $s['kind'] === 'invite' ? 'invite' : 'reset']);
        return SessionCookie::set(Response::empty(), $r, $s['token'], Sessions::TTL);
    }

    private static function linkError(LinkError $e): Response
    {
        return match ($e->reason) {
            LinkError::GONE => $e->response(404),
            LinkError::WRONG_CODE => $e->response(403, ['attempts_left' => $e->attemptsLeft]),
            default => throw $e,
        };
    }

    private static function badRequest(): Response
    {
        return ErrorCode::response(400, 'bad_request');
    }
}
