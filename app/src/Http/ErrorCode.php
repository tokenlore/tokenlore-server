<?php

declare(strict_types=1);

namespace Tokenlore\Http;

// Error responses that the website can receive: {"error": English text, "code": code} plus further fields
// (path, attempts_left, min, max …). The website never shows the text, but translates the code (key
// apiError.<code> in web/src/lib/i18n/de.ts and en.ts; a test there reads MESSAGES from this file). The plugin
// shows the text. {name} in the text stands for the extra field of the same name and applies in the translations too.
//
// Errors that only the plugin sees (delivering, pairing) still answer with Response::error without a code.
final class ErrorCode
{
    /** Code => English text. New code: add it here and translate it in de.ts and en.ts. */
    public const MESSAGES = [
        'bad_request' => 'Invalid request',
        'not_logged_in' => 'Not logged in',
        'csrf_failed' => 'CSRF check failed',
        'forbidden' => 'Not allowed',
        'too_many_requests' => 'Too many requests',
        'request_too_large' => 'Request too large',
        'unsupported_media_type' => 'Content-Type must be application/json',
        'not_found' => 'Not found',
        'method_not_allowed' => 'Method not allowed',
        'internal_error' => 'Internal error',
        'setup_incomplete' => 'Setup not finished',
        'old_database' => 'The server\'s database is from an older version; the operator must back it up, delete it and set up tokenlore again (instructions on the website).',
        'login_failed' => 'Login failed',
        'account_locked' => 'Account temporarily locked',
        'wrong_password' => 'Current password is wrong',
        'password_too_short' => 'Password too short: at least {min} characters',
        'invalid_username' => 'Invalid username: 3 to 32 characters from a-z, 0-9, dot, underscore and hyphen',
        'username_taken' => 'Username already taken',
        'username_missing' => 'Username missing',
        'unknown_user' => 'Unknown user',
        'own_session' => 'This is your own session; to sign out, use the normal sign-out',
        'session_not_found' => 'Session not found',
        'device_not_found' => 'Device not found',
        'merge_with_itself' => 'A device cannot be merged with itself',
        'invalid_device_name' => 'Invalid device name (1 to {max} characters, no control or format characters)',
        'account_not_found' => 'Account not found',
        'invalid_account_name' => 'Invalid account name (at most {max} characters, no control or format characters)',
        'not_an_integer' => 'Must be a whole number',
        'out_of_range' => 'Must be between {min} and {max}',
        'recovery_busy' => 'Too many open recovery codes, please try again later',
        'recovery_denied' => 'Recovery file missing or does not match',
        'link_gone' => 'This link is no longer valid. Ask the admin for a new one.',
        'link_not_found' => 'Link not found',
        'link_not_open' => 'The link is no longer valid',
        'link_still_open' => 'The invitation is open and cannot be removed',
        'invite_open' => 'There is already an open invitation for this address; send it again instead',
        'invite_email_taken' => 'This address already belongs to an account',
        'admin_protected' => 'The admin cannot be disabled',
        'not_admin' => 'Only the admin can hand over their role',
        'target_is_admin' => 'The account is already admin',
        'target_disabled' => 'A disabled account cannot become admin',
        'name_mismatch' => 'The name does not match the account',
        'team_view_admin' => 'The admin always sees the team overview',
        'team_view_disabled' => 'A disabled account has no team overview',
        'unknown_param' => 'Unknown parameter',
        'invalid_public_url' => 'Invalid address (expected: https://host[:port][/path], without query)',
        'invalid_certificate' => 'Invalid certificate (expected: PEM with one X.509 certificate, at most 64 KiB)',
        'invalid_setting' => 'Invalid setting: {path}',
        'unknown_setting' => 'Unknown setting: {path}',
        'invalid_user_param' => 'user must be all or a user ID',
        'invalid_range' => 'Range must be today, 7d, 30d, all or custom',
        'invalid_timezone' => 'Invalid time zone',
        'unknown_timezone' => 'Unknown time zone',
        'invalid_model' => 'Invalid model name',
        'invalid_account_id' => 'Invalid account ID',
        'invalid_unknown_account' => 'unknown_account must be 1',
        'invalid_device_id' => 'Device ID must be a positive integer',
        'filter_conflict' => 'account and unknown_account exclude each other',
        'invalid_day' => 'Day must be YYYY-MM-DD',
        'day_not_exist' => 'Day does not exist',
        'end_before_start' => 'End is before start',
        'range_too_long' => 'Range is too long',
        'mail_not_configured' => 'Sending mail is not set up: the file mail.local.php is missing or has an error',
        'mail_failed' => 'Sending mail failed; kind and detail say why',
        'mail_no_address' => 'Your account has no email address yet',
        'mail_setup_required' => 'The admin must set up sending mail first',
        'email_required' => 'Confirm your email address first',
        'email_invalid' => 'Invalid email address',
        'email_taken' => 'This address already belongs to another account',
        'email_unchanged' => 'This is already your address',
        'email_code_wrong' => 'Code wrong or expired',
        'email_for_admin' => 'The admin changes their own address under Settings → Security',
        'code_limit' => 'Too many codes requested; please wait {retry_after} seconds',
    ];

    /** English text for the code, with {name} replaced by $extra[name]. Unknown code: LogicException. */
    public static function message(string $code, array $extra = []): string
    {
        if (!isset(self::MESSAGES[$code])) {
            throw new \LogicException('Unknown error code: ' . $code);
        }
        $vars = [];
        foreach ($extra as $k => $v) {
            if (is_string($v) || is_int($v)) {
                $vars['{' . $k . '}'] = (string) $v;
            }
        }
        return strtr(self::MESSAGES[$code], $vars);
    }

    /**
     * JSON error response {"error": text, "code": $code, ...$extra}.
     *
     * @param array<string, mixed> $extra further fields (path, attempts_left, placeholders like max)
     */
    public static function response(int $status, string $code, array $extra = []): Response
    {
        return Response::json($status, ['error' => self::message($code, $extra), 'code' => $code] + $extra);
    }

    /** Plain-text error for the browser in the language of the request (PageText::lang: ?lang, cookie, Accept-Language). */
    public static function text(Request $r, int $status, string $code): Response
    {
        return Response::text($status, PageText::get(PageText::lang($r), 'plain.' . $code))
            ->withHeader('Vary', 'Accept-Language, Cookie');
    }

    /**
     * Does Accept-Language prefer German? Yes, if the language with the highest q (the first one in a tie)
     * is "de" or "de-…"; otherwise (also without the header) English, like the website (pickLang in i18n/index.ts).
     */
    public static function prefersGerman(?string $acceptLanguage): bool
    {
        $best = null;
        $bestQ = 0.0;
        foreach (explode(',', $acceptLanguage ?? '') as $part) {
            $pieces = explode(';', $part);
            $tag = strtolower(trim($pieces[0]));
            if ($tag === '') {
                continue;
            }
            $q = 1.0;
            foreach (array_slice($pieces, 1) as $param) {
                if (preg_match('/^\s*q\s*=\s*([01](?:\.\d{0,3})?)\s*\z/i', $param, $m) === 1) {
                    $q = (float) $m[1];
                }
            }
            if ($q > $bestQ) {
                $best = $tag;
                $bestQ = $q;
            }
        }
        return $best !== null && ($best === 'de' || str_starts_with($best, 'de-'));
    }
}
