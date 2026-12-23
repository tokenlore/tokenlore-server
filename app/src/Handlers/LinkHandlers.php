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

// Page for an invitation, without login (Team\Links):
//   POST /api/link         {"token"}                        → 200 {"email"}: the invited address
//   POST /api/link/redeem  {"token", "username", "password"} → 204 with session cookie (logged in, address confirmed)
// The token is only in the body, never in the path or the query, so that it does not end up in server logs (the website carries it
// in the fragment #/link/<token>, which the browser does not send). Every invalid or unknown link: 404 with the same
// message; if the address now belongs to an account: 409 invite_email_taken, the invitation is no longer valid afterwards.
// Both routes have their own limit per IP (limitIp('link'), rate like the login).
// No CSRF token: there is no session, and both require application/json (other sites cannot send that without a
// CORS preflight). Only IDs go into the security log, never tokens, addresses, names or passwords.
final class LinkHandlers
{
    private function __construct(private readonly Links $links, private readonly Audit $audit)
    {
    }

    /** @param Audit|null $audit security log (default: error_log) */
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
        $req = StrictJson::strings($r->body, ['token', 'username', 'password']);
        if ($req === null) {
            return self::badRequest();
        }
        try {
            $s = $this->links->redeem($req['token'], $req['username'], $req['password'], $r->header('user-agent'));
        } catch (LinkError $e) {
            return self::linkError($e);
        } catch (AuthError $e) {
            return match ($e->reason) {
                AuthError::INVALID_USERNAME => $e->response(400, ['path' => 'username']),
                AuthError::USERNAME_TAKEN => $e->response(409, ['path' => 'username']),
                AuthError::PASSWORD_TOO_SHORT => $e->response(400, ['path' => 'password']),
                default => throw $e,
            };
        }
        $this->audit->request($r, 'link_redeemed', $s['uid'], ['kind' => 'invite']);
        return SessionCookie::set(Response::empty(), $r, $s['token'], Sessions::TTL);
    }

    private static function linkError(LinkError $e): Response
    {
        return match ($e->reason) {
            LinkError::GONE => $e->response(404),
            LinkError::EMAIL_TAKEN => $e->response(409),
            default => throw $e,
        };
    }

    private static function badRequest(): Response
    {
        return ErrorCode::response(400, 'bad_request');
    }
}
