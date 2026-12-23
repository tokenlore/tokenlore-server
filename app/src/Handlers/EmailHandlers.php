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

// Email addresses of the accounts (Email\Addresses):
//   POST /api/email                     {"email", "password", "lang"} → 200 {"pending", "expires_at"}: code to the new address
//   POST /api/email/confirm             {"code", "lang"}              → 200 {"email"}: confirm the pending address
//   PUT  /api/admin/users/{id}/email    {"email", "lang"}             → 204: admin sets the address of a member
// The two for one's own address are the endpoints of the duty page "Your email address" and therefore also work
// while the account has no confirmed address (Email\Duty::EMAIL). POST /api/email asks for the current password only when
// the account already has a confirmed address (Settings → Security); it counts like at login, hence the limitIp('login')
// limit as when changing the password. lang: language of the mails (de, en); if missing, PageText::lang.
// Only IDs go into the security log, never addresses or codes.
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
     * @param (callable(): int)|null $clock Unix seconds (default: time()); the same clock as Addresses and the middleware
     * @param Audit|null $audit security log (default: error_log)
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
     * Code to the user's own new address. Order: form of the address (400, without checking the password), then the password, if
     * an address is already confirmed (403/423 as when changing the password), then unchanged (400), then the limits (429
     * with retry_after). The mail only goes out after the response (R4); a failed delivery appears only in the notice
     * "Sending mail is failing" and in the security log. An address already assigned to another account gets the same
     * response 200 as a free one, just as fast, but without code and mail (I5).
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
        // Address already taken (I5): same response, only the log says that no code went out.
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

    /** Confirms the pending address; wrong or expired code: 400 email_code_wrong, without the number of attempts. */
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

    /** The admin sets the address of member {id}: 204; 404 unknown, 409 already taken or for the admin themself. */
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

    /** Language from the body; empty: from the request (PageText::lang); unknown: null (400). */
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
