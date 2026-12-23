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

// "Passwort vergessen?" on the login page, without login (Email\PasswordReset):
//   POST /api/password/forgot  {"email", "lang"}                     → 200 {"ok":true}, always, whether or not the address exists
//   POST /api/password/check   {"email", "code"}                     → 204, when the code matches; does not consume it
//   POST /api/password/reset   {"email", "code", "password", "lang"} → 204 with session cookie (logged in)
// forgot sends the code only after the response (Http\AfterResponse) and attaches (empty) work even without a mail,
// so that every response takes the same time; that is why it answers with content instead of 204 (Response::withAfter). check (the step "Code prüfen" before the field for the new password) answers
// like reset with 400 email_code_wrong; a wrong code counts as a failed attempt there too. reset: 400 password_too_short (path password), 400 email_code_wrong
// (path code) for an unknown address and for a wrong or expired code alike, without the number of attempts.
// All three routes share their own limit per IP (limitIp('forgot'), rate like the login). No CSRF token: there is
// no session, and all require application/json. lang: language of the mails (de, en); if missing, PageText::lang.
// Only IDs go into the security log, never addresses, codes or passwords. The mails name only the stored
// public address, never Host or X-Forwarded-Host (M5, "password reset poisoning").
final class PasswordHandlers
{
    private const MAX_BODY = 4096;

    private function __construct(
        private readonly PasswordReset $reset,
        private readonly ServerSettings $settings,
        private readonly Audit $audit,
    ) {
    }

    /** @param Audit|null $audit security log (default: error_log) */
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
        // Without an account, like password_code_requested: the log should not reveal whose code is currently being checked.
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
        // The same for every address, logged without an account: the log should not reveal who a code went to.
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

    /** Language from the body; empty: from the request (PageText::lang); unknown: null (400). */
    private static function lang(Request $r, string $field): ?string
    {
        if ($field === '') {
            return PageText::lang($r);
        }
        return in_array($field, MailText::LANGS, true) ? $field : null;
    }

    /**
     * Server address for the mails: only the stored one; null without it (the mails then name none). Unlike the
     * paths with login (BaseUrl::effective), not the detected one: Host and X-Forwarded-Host are set here by any stranger,
     * and a code mail with their address would lure the account owner to their page.
     */
    private function server(): ?string
    {
        return $this->settings->publicUrl();
    }
}
