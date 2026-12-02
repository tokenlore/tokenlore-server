<?php

declare(strict_types=1);

namespace Tokenlore\Stats;

use InvalidArgumentException;
use Tokenlore\Http\ErrorCode;

// Ungültiger Abfrageparameter (wie paramError im Go-Server). Der Eingabewert steht nie in der Meldung.
// Handler antworten mit 400 {"error": Meldung, "code": $errorCode, "path": Parametername}; der Code steht in Http\ErrorCode.
final class ParamError extends InvalidArgumentException
{
    public function __construct(public readonly string $path, public readonly string $errorCode)
    {
        parent::__construct(ErrorCode::message($errorCode));
    }
}
