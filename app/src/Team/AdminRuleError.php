<?php

declare(strict_types=1);

namespace Tokenlore\Team;

use Tokenlore\Http\ErrorCode;
use Tokenlore\Http\Response;

// A change violates "exactly one admin" (handover, blocking). Handlers answer with 409, with
// NAME_MISMATCH with 400 and path username. Nothing is written then.
final class AdminRuleError extends \RuntimeException
{
    /** Nobody can block the admin. */
    public const ADMIN_PROTECTED = 'admin_protected';
    /** Only the admin themself hands over their role. */
    public const NOT_ADMIN = 'not_admin';
    /** The target of the handover is already admin (the admin themself). */
    public const TARGET_IS_ADMIN = 'target_is_admin';
    /** A blocked account cannot become admin. */
    public const TARGET_DISABLED = 'target_disabled';
    /** The typed name does not match the account that should become admin. */
    public const NAME_MISMATCH = 'name_mismatch';

    public function __construct(public readonly string $reason)
    {
        parent::__construct(ErrorCode::message($reason));
    }

    /**
     * Error response of the API; the code is $reason.
     *
     * @param array<string, mixed> $extra further fields, such as path
     */
    public function response(int $status, array $extra = []): Response
    {
        return ErrorCode::response($status, $this->reason, $extra);
    }
}
