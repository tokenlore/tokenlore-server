<?php

declare(strict_types=1);

namespace Tokenlore\Setup;

use Tokenlore\Http\ErrorCode;

// Emergency access denied: file missing, too old, too large, not a regular file, or file and code do not
// match an issued, valid code. Intentionally one text for all cases. Handlers answer with 403.
final class RecoveryDenied extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct(ErrorCode::message('recovery_denied'));
    }
}
