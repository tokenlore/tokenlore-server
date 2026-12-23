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

// Emergency access without login: POST /api/recovery/start, /api/recovery/check {"code"} (check the file, consumes nothing)
// and /api/recovery/finish {"code", "username", "password"}; username takes a username or an email address
// (see Setup\Recovery), the response names the account: {"username", "email"} (email null without an address). All with a limit per IP (limitIp('recovery'): rate like the login, but its own bucket, so that recovery spam
// does not block the login and vice versa), which applies before any work.
// No CSRF token: there is no session, and check and finish require application/json (other sites cannot send that
// without a CORS preflight); the actual proof is in any case the file in the data directory.
// Start, passed check, completion and rejection are in the security log, never with the code, name or password.
final class RecoveryHandlers
{
    private function __construct(private readonly Recovery $recovery, private readonly Audit $audit)
    {
    }

    /** @param Audit|null $audit security log (default: error_log) */
    public static function register(Router $router, Middleware $mw, Recovery $recovery, ?Audit $audit = null): void
    {
        $h = new self($recovery, $audit ?? new Audit());
        // start has no body (the website does not send a content type either).
        $router->add('POST', '/api/recovery/start', Middleware::chain($h->start(...), $mw->limitIp('recovery'), $mw->maxBody(4096)));
        $router->add('POST', '/api/recovery/check', Middleware::chain($h->check(...), $mw->limitIp('recovery'), $mw->jsonOnly(), $mw->maxBody(4096)));
        $router->add('POST', '/api/recovery/finish', Middleware::chain($h->finish(...), $mw->limitIp('recovery'), $mw->jsonOnly(), $mw->maxBody(4096)));
    }

    private function start(Request $r): Response
    {
        try {
            $s = $this->recovery->start();
        } catch (RecoveryBusy $e) {
            // All slots taken, none old enough: the code of an authorized person is not displaced. Deliberately not in the
            // security log: a distributed attacker (the case here) would otherwise determine the number of lines, and the
            // rate limit per IP only limits the single address. The 429 response itself shows the state.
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
        // Name and address only after the file check has passed: whoever gets that far has access to the data directory.
        return Response::json(200, ['username' => $account['username'], 'email' => $account['email']]);
    }
}
