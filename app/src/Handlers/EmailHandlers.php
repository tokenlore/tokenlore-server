<?php

declare(strict_types=1);

namespace Tokenlore\Handlers;

use Closure;
use Tokenlore\Audit;
use Tokenlore\Auth\AuthError;
use Tokenlore\Auth\Sessions;
use Tokenlore\Config\BaseUrl;
use Tokenlore\Config\ServerSettings;
use Tokenlore\Email\AddressError;
use Tokenlore\Email\Addresses;
use Tokenlore\Email\CodeLimit;
use Tokenlore\Email\Duty;
use Tokenlore\Http\ErrorCode;
use Tokenlore\Http\Middleware;
use Tokenlore\Http\PageText;
use Tokenlore\Http\Request;
use Tokenlore\Http\Response;
use Tokenlore\Http\Router;
use Tokenlore\Mail\MailText;
use Tokenlore\Util\Time;

// E-Mail-Adressen der Konten (Email\Addresses):
//   POST /api/email                     {"email", "password", "lang"} → 200 {"pending", "expires_at"}: Code an die neue Adresse
//   POST /api/email/confirm             {"code", "lang"}              → 200 {"email"}: ausstehende Adresse bestätigen
//   PUT  /api/admin/users/{id}/email    {"email", "lang"}             → 204: Admin setzt die Adresse eines Mitglieds
// Die eigenen beiden sind die Endpunkte der Pflicht-Seite „Deine E-Mail-Adresse“ und gehen deshalb auch, solange das
// Konto keine bestätigte Adresse hat (Email\Duty::EMAIL). Das aktuelle Passwort verlangt POST /api/email nur, wenn das
// Konto schon eine bestätigte Adresse hat (Einstellungen → Sicherheit); es zählt wie bei der Anmeldung, deshalb die
// Grenze limitIp('login') wie beim Passwortwechsel. lang: Sprache der Mails (de, en); fehlt sie, PageText::lang.
// Ins Sicherheitsprotokoll kommen nur IDs, nie Adressen oder Codes.
final class EmailHandlers
{
    private const MAX_BODY = 4096;
    private const ID_PATTERN = '/^[1-9][0-9]{0,15}\z/';

    private readonly Closure $clock;

    /** @param callable(): int $clock */
    private function __construct(
        private readonly Addresses $addresses,
        private readonly Sessions $sessions,
        private readonly ServerSettings $settings,
        callable $clock,
        private readonly Audit $audit,
    ) {
        $this->clock = Closure::fromCallable($clock);
    }

    /**
     * @param (callable(): int)|null $clock Unix-Sekunden (Standard: time()); dieselbe Uhr wie Addresses und die Middleware
     * @param Audit|null $audit Sicherheitsprotokoll (Standard: error_log)
     */
    public static function register(
        Router $router,
        Middleware $mw,
        Addresses $addresses,
        Sessions $sessions,
        ServerSettings $settings,
        ?callable $clock = null,
        ?Audit $audit = null,
    ): void {
        $h = new self($addresses, $sessions, $settings, $clock ?? time(...), $audit ?? new Audit());
        $own = static fn(callable $handler): callable => Middleware::chain($handler, $mw->requireSession(Duty::EMAIL), $mw->requireCsrf(),
            $mw->limitIp('login'), $mw->jsonOnly(), $mw->maxBody(self::MAX_BODY));
        $router->add('POST', '/api/email', $own($h->request(...)));
        $router->add('POST', '/api/email/confirm', $own($h->confirm(...)));
        $router->add('PUT', '/api/admin/users/{id}/email', Middleware::chain($h->setForMember(...), $mw->requireSession(), $mw->requireCsrf(),
            $mw->requireAdmin(), $mw->jsonOnly(), $mw->maxBody(self::MAX_BODY)));
    }

    /**
     * Code an die neue eigene Adresse. Reihenfolge: Form der Adresse (400, ohne Passwortprüfung), dann das Passwort, wenn
     * schon eine Adresse bestätigt ist (403/423 wie beim Passwortwechsel), dann unverändert (400), dann die Grenzen (429
     * mit retry_after). Die Mail geht erst nach der Antwort raus (R4); ein gescheiterter Versand steht nur im Hinweis
     * „Mailversand gestört“ und im Sicherheitsprotokoll. Eine an ein anderes Konto vergebene Adresse bekommt dieselbe
     * Antwort 200 wie eine freie, gleich schnell, nur ohne Code und Mail (I5).
     */
    private function request(Request $r): Response
    {
        $req = StrictJson::strings($r->body, ['email', 'password', 'lang']);
        $lang = $req === null ? null : self::lang($r, $req['lang']);
        if ($req === null || $lang === null) {
            return self::badRequest();
        }
        $uid = (int) $r->attr('uid');
        try {
            $address = Addresses::clean($req['email']);
            if ($this->addresses->confirmed($uid) !== null) {
                $this->sessions->confirmPassword($uid, $req['password'], ($this->clock)());
            }
            $pending = $this->addresses->requestCode($uid, $address, $lang, $this->server($r));
        } catch (AddressError $e) {
            return self::addressError($e);
        } catch (AuthError $e) {
            $way = ['via' => 'change_email'];
            return match ($e->reason) {
                AuthError::LOCKED => $this->audited($r, 'login_locked', $uid, ErrorCode::response(423, 'account_locked'), $way),
                AuthError::BAD_CREDENTIALS => $this->audited($r, 'login_failed', $uid, ErrorCode::response(403, 'wrong_password'), $way),
                default => throw $e,
            };
        } catch (CodeLimit $e) {
            return self::codeLimit($e);
        }
        // Vergebene Adresse (I5): dieselbe Antwort, nur das Protokoll sagt, dass kein Code rausging.
        $this->audit->request($r, $pending['issued'] ? 'email_code_sent' : 'email_code_withheld', $uid);
        $send = $pending['send'];
        $audit = $this->audit;
        return Response::json(200, ['pending' => $pending['pending'], 'expires_at' => Time::isoSec($pending['expires_at'])])
            ->withAfter(static function () use ($send, $audit, $r, $uid): void {
                $kind = $send();
                if ($kind !== null) {
                    $audit->request($r, 'email_code_failed', $uid, ['kind' => $kind]);
                }
            });
    }

    /** Bestätigt die ausstehende Adresse; falscher oder abgelaufener Code: 400 email_code_wrong, ohne Zahl der Versuche. */
    private function confirm(Request $r): Response
    {
        $req = StrictJson::strings($r->body, ['code', 'lang']);
        $lang = $req === null ? null : self::lang($r, $req['lang']);
        if ($req === null || $lang === null) {
            return self::badRequest();
        }
        $uid = (int) $r->attr('uid');
        try {
            $address = $this->addresses->confirm($uid, $req['code'], $lang, $this->server($r));
        } catch (AddressError $e) {
            if ($e->reason === AddressError::WRONG_CODE) {
                $this->audit->request($r, 'email_wrong_code', $uid);
            }
            return self::addressError($e);
        }
        $this->audit->request($r, 'email_confirmed', $uid);
        return Response::json(200, ['email' => $address]);
    }

    /** Der Admin setzt die Adresse des Mitglieds {id}: 204; 404 unbekannt, 409 vergeben oder für den Admin selbst. */
    private function setForMember(Request $r, array $p): Response
    {
        $raw = $p['id'] ?? '';
        if (preg_match(self::ID_PATTERN, $raw) !== 1) {
            return AuthError::of(AuthError::UNKNOWN_USER)->response(404);
        }
        $id = (int) $raw;
        $req = StrictJson::strings($r->body, ['email', 'lang']);
        $lang = $req === null ? null : self::lang($r, $req['lang']);
        if ($req === null || $lang === null) {
            return self::badRequest();
        }
        try {
            $changed = $this->addresses->setByAdmin($id, $req['email'], $lang, $this->server($r));
        } catch (AddressError $e) {
            return self::addressError($e);
        } catch (AuthError $e) {
            return $e->reason === AuthError::UNKNOWN_USER ? $e->response(404) : throw $e;
        }
        if ($changed) {
            $this->audit->request($r, 'admin_email_set', (int) $r->attr('uid'), ['account' => $id]);
        }
        return Response::empty();
    }

    /** Sprache aus dem Rumpf; leer: nach der Anfrage (PageText::lang); unbekannt: null (400). */
    private static function lang(Request $r, string $field): ?string
    {
        if ($field === '') {
            return PageText::lang($r);
        }
        return in_array($field, MailText::LANGS, true) ? $field : null;
    }

    private function server(Request $r): string
    {
        return BaseUrl::effective($r, $this->settings->publicUrl(), $this->settings->trustProxy());
    }

    private static function addressError(AddressError $e): Response
    {
        return match ($e->reason) {
            AddressError::INVALID, AddressError::UNCHANGED => $e->response(400, ['path' => 'email']),
            AddressError::WRONG_CODE => $e->response(400, ['path' => 'code']),
            AddressError::TAKEN, AddressError::FOR_ADMIN => $e->response(409, ['path' => 'email']),
        };
    }

    private static function codeLimit(CodeLimit $e): Response
    {
        return ErrorCode::response(429, 'code_limit', ['retry_after' => $e->retryAfter])->withHeader('Retry-After', (string) $e->retryAfter);
    }

    /** @param array<string,int|string> $fields */
    private function audited(Request $r, string $event, int $uid, Response $response, array $fields): Response
    {
        $this->audit->request($r, $event, $uid, $fields);
        return $response;
    }

    private static function badRequest(): Response
    {
        return ErrorCode::response(400, 'bad_request');
    }
}
