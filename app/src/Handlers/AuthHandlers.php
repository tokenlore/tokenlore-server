<?php

declare(strict_types=1);

namespace Tokenlore\Handlers;

use Closure;
use Tokenlore\Audit;
use Tokenlore\Auth\AuthError;
use Tokenlore\Auth\Sessions;
use Tokenlore\Auth\Users;
use Tokenlore\Email\Duty;
use Tokenlore\Http\Middleware;
use Tokenlore\Http\ErrorCode;
use Tokenlore\Http\Request;
use Tokenlore\Http\Response;
use Tokenlore\Http\Router;
use Tokenlore\Http\SessionCookie;
use Tokenlore\Stats\Stats;

// Sign-in, sign-out, the user's own account, password change, change of one's own username, list of one's own sessions and their revocation (individually or
// all others); behaviour, status
// and texts like internal/httpapi/auth_handlers.go and account_handlers.go. The limit per IP for login,
// password change and name change is limitIp('login'); there is no limit for simultaneous sign-ins (MaxLogins).
final class AuthHandlers
{
    private readonly Closure $clock;

    /** @param callable(): int $clock Unix seconds */
    private function __construct(
        private readonly Sessions $sessions,
        private readonly Users $users,
        callable $clock,
        private readonly Audit $audit,
        private readonly ?string $serverVersion,
        private readonly ?Stats $stats,
        private readonly ?Duty $duty,
    )
    {
        $this->clock = Closure::fromCallable($clock);
    }

    /**
     * @param (callable(): int)|null $clock Unix seconds (default: time()); same clock as the middleware
     * @param Audit|null $audit security log (default: error_log)
     * @param string|null $serverVersion version from VERSION (ServerVersion::read); null = unknown
     * @param Stats|null $stats for data_since in /api/me; null = without (always null)
     * @param Duty|null $duty duty that comes before everything else (mail sending, confirmed address) for /api/me; null = without
     *        (tests): duty, mail_ready and mail_error are then null
     */
    public static function register(
        Router $router,
        Middleware $mw,
        Sessions $sessions,
        Users $users,
        ?callable $clock = null,
        ?Audit $audit = null,
        ?string $serverVersion = null,
        ?Stats $stats = null,
        ?Duty $duty = null,
    ): void {
        $h = new self($sessions, $users, $clock ?? time(...), $audit ?? new Audit(), $serverVersion, $stats, $duty);
        // /api/me and sign-out also work as long as a duty applies: the website reads from it which duty page it
        // shows.
        $anyDuty = [Duty::MAIL, Duty::EMAIL];
        $router->add('POST', '/api/login', Middleware::chain($h->login(...), $mw->limitIp('login'), $mw->jsonOnly(), $mw->maxBody(4096)));
        $router->add('POST', '/api/logout', Middleware::chain($h->logout(...), $mw->requireSession(...$anyDuty), $mw->requireCsrf()));
        $router->add('GET', '/api/me', Middleware::chain($h->me(...), $mw->requireSession(...$anyDuty), $mw->requireCsrf()));
        // Change password: login limit like the sign-in (Argon2id, failed attempts count).
        $router->add('POST', '/api/password', Middleware::chain(
            $h->changePassword(...),
            $mw->requireSession(),
            $mw->requireCsrf(),
            $mw->limitIp('login'),
            $mw->jsonOnly(),
            $mw->maxBody(4096),
        ));
        // Change one's own username: same limit, because here too the current password is checked.
        $router->add('POST', '/api/username', Middleware::chain(
            $h->changeUsername(...),
            $mw->requireSession(),
            $mw->requireCsrf(),
            $mw->limitIp('login'),
            $mw->jsonOnly(),
            $mw->maxBody(4096),
        ));
        $router->add('GET', '/api/sessions', Middleware::chain($h->listSessions(...), $mw->requireSession(), $mw->requireCsrf()));
        $router->add('POST', '/api/sessions/{id}/revoke', Middleware::chain($h->revokeSession(...), $mw->requireSession(), $mw->requireCsrf()));
        $router->add('POST', '/api/sessions/revoke-others', Middleware::chain($h->revokeOthers(...), $mw->requireSession(), $mw->requireCsrf()));
    }

    private function login(Request $r): Response
    {
        $req = StrictJson::strings($r->body, ['username', 'password']);
        if ($req === null) {
            return ErrorCode::response(400, 'bad_request');
        }
        try {
            $s = $this->sessions->login($req['username'], $req['password'], ($this->clock)(), $r->header('user-agent'));
        } catch (AuthError $e) {
            // User ID null: unknown username or unknown address (the input itself is never logged).
            // Blocked after failed attempts answers as wrong: otherwise the sign-in with an address would reveal whether
            // there is an account for an address. Only the log distinguishes (login_locked).
            return match ($e->reason) {
                AuthError::LOCKED => $this->audited($r, 'login_locked', $e->uid, ErrorCode::response(401, 'login_failed')),
                AuthError::BAD_CREDENTIALS => $this->audited($r, 'login_failed', $e->uid, ErrorCode::response(401, 'login_failed')),
                default => throw $e,
            };
        }
        $this->audit->request($r, 'login_ok', $s['uid']);
        return SessionCookie::set(Response::empty(), $r, $s['token'], Sessions::TTL);
    }

    private function logout(Request $r): Response
    {
        $token = SessionCookie::token($r);
        if ($token !== null) {
            $this->sessions->logout($token);
        }
        $this->audit->request($r, 'logout', (int) $r->attr('uid'));
        return SessionCookie::set(Response::empty(), $r, '', 0);
    }

    /** @param array<string,int|string> $fields */
    private function audited(Request $r, string $event, ?int $uid, Response $response, array $fields = []): Response
    {
        $this->audit->request($r, $event, $uid, $fields);
        return $response;
    }

    private function me(Request $r): Response
    {
        $user = $this->users->byId((int) $r->attr('uid'));
        if ($user === null) {
            return ErrorCode::response(401, 'not_logged_in');
        }
        // Keys alphabetically like the Go response (map), plus role and server version (only visible when signed in).
        // team_view: whether the account sees the team page (admin always, member with the switch on; the middleware reads the
        // switch freshly on every request). data_since: first day with data, for the calendar; whoever sees the team page
        // gets it across all users.
        // duty: the duty page that the website shows before everything else (Email\Duty), or null. email: the address of the
        // account (address, also set by the admin and unconfirmed), whether confirmed, and a pending new one (pending).
        // mail_error: the last failed sending (notice "Mailversand gestört"), only for the admin.
        $admin = $user['role'] === 'admin';
        $team = $admin || $r->attr('team_view') === true;
        return Response::json(200, [
            'csrf_token' => (string) $r->attr('csrf'),
            'data_since' => $this->stats?->firstDay($team ? null : [$user['id']]),
            'duty' => $this->duty?->of($user['id']),
            'email' => ['address' => $user['email'], 'confirmed' => $user['email_confirmed'], 'pending' => $user['email_pending']],
            'mail_error' => $admin ? $this->duty?->mailError() : null,
            'mail_ready' => $this->duty?->mailReady(),
            'role' => $user['role'],
            'server_version' => $this->serverVersion,
            'team_view' => $team,
            'username' => $user['username'],
        ]);
    }

    /**
     * A wrong current password counts like a failed attempt at the sign-in; during a block
     * it is not checked (no password oracle).
     */
    private function changePassword(Request $r): Response
    {
        $req = StrictJson::strings($r->body, ['current', 'new']);
        if ($req === null) {
            return ErrorCode::response(400, 'bad_request');
        }
        $token = SessionCookie::token($r);
        if ($token === null) {
            return ErrorCode::response(401, 'not_logged_in');
        }
        $uid = (int) $r->attr('uid');
        $way = ['via' => 'change_password'];
        try {
            $this->sessions->changePassword($uid, $req['current'], $req['new'], Sessions::hashToken($token), ($this->clock)());
        } catch (AuthError $e) {
            return match ($e->reason) {
                // path "new": the website shows the error at the "Neues Passwort" field.
                AuthError::PASSWORD_TOO_SHORT => $e->response(400, ['path' => 'new']),
                AuthError::LOCKED => $this->audited($r, 'login_locked', $uid, ErrorCode::response(423, 'account_locked'), $way),
                AuthError::BAD_CREDENTIALS => $this->audited($r, 'login_failed', $uid, ErrorCode::response(403, 'wrong_password'), $way),
                default => throw $e,
            };
        }
        $this->audit->request($r, 'password_changed', $uid);
        return Response::empty();
    }

    /**
     * Changes the username of the signed-in account; other users' names are not reachable (only one's own uid).
     * The current password counts as in changePassword. Name and old name never go into the security log.
     */
    private function changeUsername(Request $r): Response
    {
        $req = StrictJson::strings($r->body, ['current', 'username']);
        if ($req === null) {
            return ErrorCode::response(400, 'bad_request');
        }
        $uid = (int) $r->attr('uid');
        $way = ['via' => 'change_username'];
        try {
            $this->sessions->changeUsername($uid, $req['current'], $req['username'], ($this->clock)());
        } catch (AuthError $e) {
            return match ($e->reason) {
                AuthError::INVALID_USERNAME => $e->response(400, ['path' => 'username']),
                AuthError::USERNAME_TAKEN => $e->response(409, ['path' => 'username']),
                AuthError::LOCKED => $this->audited($r, 'login_locked', $uid, ErrorCode::response(423, 'account_locked'), $way),
                AuthError::BAD_CREDENTIALS => $this->audited($r, 'login_failed', $uid, ErrorCode::response(403, 'wrong_password'), $way),
                default => throw $e,
            };
        }
        $this->audit->request($r, 'username_changed', $uid);
        return Response::empty();
    }

    private function listSessions(Request $r): Response
    {
        $token = SessionCookie::token($r);
        if ($token === null) {
            return ErrorCode::response(401, 'not_logged_in');
        }
        return Response::json(200, ['sessions' => $this->sessions->list((int) $r->attr('uid'), Sessions::hashToken($token), ($this->clock)())]);
    }

    /**
     * Signs out another of the user's own sessions. The server rejects the current one (409, sign-out goes through
     * /api/logout); other users' and unknown identifiers look the same (404).
     *
     * @param array<string,string> $params
     */
    private function revokeSession(Request $r, array $params): Response
    {
        $token = SessionCookie::token($r);
        if ($token === null) {
            return ErrorCode::response(401, 'not_logged_in');
        }
        $id = $params['id'] ?? '';
        $uid = (int) $r->attr('uid');
        $result = preg_match('/^[0-9a-f]{32}$/D', $id) === 1
            ? $this->sessions->revokeOne($uid, $id, Sessions::hashToken($token), ($this->clock)())
            : Sessions::UNKNOWN;
        return match ($result) {
            Sessions::REVOKED => $this->audited($r, 'session_revoked', $uid, Response::empty()),
            Sessions::CURRENT => ErrorCode::response(409, 'own_session'),
            default => ErrorCode::response(404, 'session_not_found'),
        };
    }

    private function revokeOthers(Request $r): Response
    {
        $token = SessionCookie::token($r);
        if ($token === null) {
            return ErrorCode::response(401, 'not_logged_in');
        }
        $n = $this->sessions->revoke((int) $r->attr('uid'), Sessions::hashToken($token));
        $this->audit->request($r, 'sessions_revoked', (int) $r->attr('uid'), ['count' => $n]);
        return Response::json(200, ['revoked' => $n]);
    }
}
