<?php

declare(strict_types=1);

namespace Tokenlore\Config;

use InvalidArgumentException;
use Tokenlore\Http\ErrorCode;

// Invalid server setting (ServerSettings::save): code (Http\ErrorCode) and the affected field, so that the API
// shows the error at the right input field (path).
final class SettingError extends InvalidArgumentException
{
    public function __construct(public readonly string $errorCode, public readonly string $field)
    {
        parent::__construct(ErrorCode::message($errorCode, ['path' => $field]));
    }
}
