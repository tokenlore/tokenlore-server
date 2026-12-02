<?php

declare(strict_types=1);

namespace Tokenlore\Auth;

use Tokenlore\Http\ErrorCode;
use Tokenlore\Http\Response;

// Erwartbare Fehler von Konten und Sitzungen (wie die Err…-Werte in internal/auth). $reason sagt,
// welcher es ist; die Handler leiten daraus Status und Code ab (response()). Die API antwortet mit dem englischen Text
// aus Http\ErrorCode, die Einrichtungsseite mit dem Text zu error.auth.<reason> aus Http\PageText.
final class AuthError extends \RuntimeException
{
    public const BAD_CREDENTIALS = 'bad_credentials';
    public const LOCKED = 'locked';
    public const UNKNOWN_USER = 'unknown_user';
    public const PASSWORD_TOO_SHORT = 'password_too_short';
    public const INVALID_USERNAME = 'invalid_username';
    public const USERNAME_TAKEN = 'username_taken';
    public const INVALID_ROLE = 'invalid_role';

    /** $uid: betroffenes Konto, wenn bekannt (nur fürs Sicherheitsprotokoll, nie nach außen). */
    private function __construct(public readonly string $reason, public readonly ?int $uid)
    {
        parent::__construct('Auth error: ' . $reason);
    }

    /**
     * Fehlerantwort der API; der Code ist $reason (nur für unknown_user, password_too_short, invalid_username und
     * username_taken vorgesehen; bei password_too_short mit der Mindestlänge als min).
     *
     * @param array<string, mixed> $extra weitere Felder, etwa path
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
