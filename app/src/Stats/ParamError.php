<?php

declare(strict_types=1);

namespace Tokenlore\Stats;

use InvalidArgumentException;
use Tokenlore\Http\ErrorCode;

// Invalid query parameter (like paramError in the Go server). The input value is never in the message.
// Handlers answer with 400 {"error": message, "code": $errorCode, "path": parameter name}; the code is in Http\ErrorCode.
final class ParamError extends InvalidArgumentException
{
    public function __construct(public readonly string $path, public readonly string $errorCode)
    {
        parent::__construct(ErrorCode::message($errorCode));
    }
}
