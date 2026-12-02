<?php

declare(strict_types=1);

namespace Tokenlore\Config;

use InvalidArgumentException;
use Tokenlore\Http\ErrorCode;

// Ungültige Server-Einstellung (ServerSettings::save): Code (Http\ErrorCode) und das betroffene Feld, damit die API
// den Fehler beim richtigen Eingabefeld zeigt (path).
final class SettingError extends InvalidArgumentException
{
    public function __construct(public readonly string $errorCode, public readonly string $field)
    {
        parent::__construct(ErrorCode::message($errorCode, ['path' => $field]));
    }
}
