<?php

declare(strict_types=1);

namespace Tokenlore\Setup;

use Tokenlore\Http\ErrorCode;

// There are already as many valid emergency codes open as the table holds at most, and none is old enough
// to displace. Handlers answer with 429 and Retry-After ($retryAfter, whole seconds, at least 1).
final class RecoveryBusy extends \RuntimeException
{
    public function __construct(public readonly int $retryAfter)
    {
        parent::__construct(ErrorCode::message('recovery_busy'));
    }
}
