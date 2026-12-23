<?php

declare(strict_types=1);

namespace Tokenlore\Accounts;

use RuntimeException;

// Errors of the account management (like ErrNotFound and ErrInvalid in internal/accounts):
// NOT_FOUND applies to unknown accounts and those of another user, INVALID to invalid names.
final class AccountError extends RuntimeException
{
    public const NOT_FOUND = 'not_found';
    public const INVALID = 'invalid';

    private function __construct(public readonly string $kind, string $message)
    {
        parent::__construct($message);
    }

    public static function notFound(): self
    {
        return new self(self::NOT_FOUND, 'not found');
    }

    public static function invalid(): self
    {
        return new self(self::INVALID, 'invalid input');
    }
}
