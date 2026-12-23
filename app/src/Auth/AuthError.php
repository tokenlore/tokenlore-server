<?php

declare(strict_types=1);

namespace Tokenlore\Auth;

use Tokenlore\Http\ErrorCode;
use Tokenlore\Http\Response;

// Expected errors from accounts and sessions (like the Err… values in internal/auth). $reason says
// which one it is; the handlers derive status and code from it (response()). The API answers with the English text
// from Http\ErrorCode, the setup page with the text for error.auth.<reason> from Http\PageText.
final class AuthError extends \RuntimeException
{
    public const BAD_CREDENTIALS = 'bad_credentials';
    public const LOCKED = 'locked';
    public const UNKNOWN_USER = 'unknown_user';
    public const PASSWORD_TOO_SHORT = 'password_too_short';
    public const INVALID_USERNAME = 'invalid_username';
    public const USERNAME_TAKEN = 'username_taken';
    public const INVALID_ROLE = 'invalid_role';

    /** $uid: affected account, if known (only for the security log, never outward). */
    private function __construct(public readonly string $reason, public readonly ?int $uid)
    {
        parent::__construct('Auth error: ' . $reason);
    }

    /**
     * Error response of the API; the code is $reason (only intended for unknown_user, password_too_short,
     * invalid_username and username_taken; for password_too_short with the minimum length as min).
     *
     * @param array<string, mixed> $extra further fields, such as path
     */
    public function response(int $status, array $extra = []): Response
    {
        $params = $this->reason === self::PASSWORD_TOO_SHORT ? ['min' => Users::MIN_PASSWORD_LEN] : [];
        return ErrorCode::response($status, $this->reason, $extra + $params);
    }

    public static function of(string $reason, ?int $uid = null): self
    {
        return new self($reason, $uid);
    }
}
