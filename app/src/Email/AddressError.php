<?php

declare(strict_types=1);

namespace Tokenlore\Email;

use Tokenlore\Http\ErrorCode;
use Tokenlore\Http\Response;

// An address cannot be set or confirmed (Addresses). Handlers: INVALID and UNCHANGED 400 with path email,
// TAKEN and FOR_ADMIN 409, WRONG_CODE 400 (without the number of remaining attempts).
final class AddressError extends \RuntimeException
{
    /** No valid address (Mail\Message::validAddress: only ASCII, at most 254 characters). */
    public const INVALID = 'invalid';
    /**
     * The address is already attached to another account: when set by the admin and when confirming, if it was
     * taken in the meantime. Never when requesting a code (Addresses::requestCode then answers as usual, I5).
     */
    public const TAKEN = 'taken';
    /** The address is already the user's confirmed address. */
    public const UNCHANGED = 'unchanged';
    /** Code wrong, expired, used up or none outstanding: the same answer for all. */
    public const WRONG_CODE = 'wrong_code';
    /** The admin only sets addresses for members; the admin's own address is changed under Settings -> Security. */
    public const FOR_ADMIN = 'for_admin';

    /** Reason => code of the API response (Http\ErrorCode). */
    private const CODES = [
        self::INVALID => 'email_invalid',
        self::TAKEN => 'email_taken',
        self::UNCHANGED => 'email_unchanged',
        self::WRONG_CODE => 'email_code_wrong',
        self::FOR_ADMIN => 'email_for_admin',
    ];

    public function __construct(public readonly string $reason)
    {
        parent::__construct(ErrorCode::message(self::CODES[$reason]));
    }

    /** @param array<string, mixed> $extra further fields, such as path */
    public function response(int $status, array $extra = []): Response
    {
        return ErrorCode::response($status, self::CODES[$this->reason], $extra);
    }
}
