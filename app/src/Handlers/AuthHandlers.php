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

// Anmeldung, Abmeldung, eigenes Konto, Passwortwechsel, eigener Benutzername, Liste der eigenen Sitzungen und ihr Widerruf (einzeln oder
// alle anderen); Verhalten, Status
// und Texte wie internal/httpapi/auth_handlers.go und account_handlers.go. Die Grenze je IP für Login,
// Passwortwechsel und Namenswechsel ist limitIp('login'); eine Grenze gleichzeitiger Anmeldungen (MaxLogins) gibt es nicht.
final class AuthHandlers
{
    private readonly Closure $clock;

    /** @param callable(): int $clock Unix-Sekunden */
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
     * @param (callable(): int)|null $clock Unix-Sekunden (Standard: time()); dieselbe Uhr wie die Middleware
     * @param Audit|null $audit Sicherheitsprotokoll (Standard: error_log)
     * @param string|null $serverVersion Version aus VERSION (ServerVersion::read); null = unbekannt
     * @param Stats|null $stats für data_since in /api/me; null = ohne (immer null)
     * @param Duty|null $duty Pflicht vor allem anderen (Mailversand, bestätigte Adresse) für /api/me; null = ohne
     *        (Tests): duty, mail_ready und mail_error sind dann null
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
        // /api/me und Abmelden gehen auch, solange eine Pflicht greift: Die Webseite liest daraus, welche Pflicht-Seite sie
        // zeigt.
        $anyDuty = [Duty::MAIL, Duty::EMAIL];
        $router->add('POST', '/api/login', Middleware::chain($h->login(...), $mw->limitIp('login'), $mw->jsonOnly(), $mw->maxBody(4096)));
        $router->add('POST', '/api/logout', Middleware::chain($h->logout(...), $mw->requireSession(...$anyDuty), $mw->requireCsrf()));
        $router->add('GET', '/api/me', Middleware::chain($h->me(...), $mw->requireSession(...$anyDuty), $mw->requireCsrf()));
        // Passwort ändern: Login-Grenze wie die Anmeldung (Argon2id, Fehlversuche zählen).
        $router->add('POST', '/api/password', Middleware::chain(
            $h->changePassword(...),
            $mw->requireSession(),
            $mw->requireCsrf(),
            $mw->limitIp('login'),
            $mw->jsonOnly(),
            $mw->maxBody(4096),
        ));
        // Eigenen Benutzernamen ändern: dieselbe Grenze, denn auch hier wird das aktuelle Passwort geprüft.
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
            // Nutzer-ID null: unbekannter Benutzername oder unbekannte Adresse (die Eingabe selbst wird nie protokolliert).
            // Gesperrt nach Fehlversuchen antwortet wie falsch: Sonst verriete die Anmeldung mit Adresse, ob es zu
            // einer Adresse ein Konto gibt. Nur das Protokoll unterscheidet (login_locked).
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
        // Schlüssel alphabetisch wie die Go-Antwort (map), ergänzt um Rolle und Serverversion (nur angemeldet sichtbar).
        // team_view: ob das Konto die Team-Seite sieht (Admin immer, Mitglied mit Schalter an; Middleware liest den
        // Schalter je Anfrage frisch). data_since: erster Tag mit Daten, für den Kalender; wer die Team-Seite sieht,
        // bekommt ihn über alle Nutzer.
        // duty: die Pflicht-Seite, die die Webseite vor allem anderen zeigt (Email\Duty), oder null. email: die Adresse des
        // Kontos (address, auch vom Admin gesetzt und unbestätigt), ob bestätigt, und eine ausstehende neue (pending).
        // mail_error: der letzte gescheiterte Versand (Hinweis „Mailversand gestört“), nur für den Admin.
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
     * Ein falsches aktuelles Passwort zählt wie ein Fehlversuch bei der Anmeldung; während einer Sperre
     * wird es nicht geprüft (kein Passwort-Orakel).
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
                // path "new": die Webseite zeigt den Fehler am Feld „Neues Passwort“.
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
     * Ändert den Benutzernamen des angemeldeten Kontos; fremde Namen sind nicht erreichbar (nur die eigene uid).
     * Das aktuelle Passwort zählt wie bei changePassword. Name und alter Name kommen nie ins Sicherheitsprotokoll.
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
     * Meldet eine andere eigene Sitzung ab. Die eigene laufende lehnt der Server ab (409, Abmelden geht über
     * /api/logout); fremde und unbekannte Kennungen sehen gleich aus (404).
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
