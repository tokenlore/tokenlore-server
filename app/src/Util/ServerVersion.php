<?php

declare(strict_types=1);

namespace Tokenlore\Util;

// Version des Servers aus der Datei VERSION im Installationsordner (liegt im Paket, siehe DistBuilder).
// Fehlt sie oder steht etwas anderes als x.y.z darin, ist die Version unbekannt (null).
final class ServerVersion
{
    private const PATTERN = '/^\d{1,4}\.\d{1,4}\.\d{1,4}\z/';

    public static function read(string $installDir): ?string
    {
        $file = $installDir . '/VERSION';
        if (!is_file($file)) {
            return null;
        }
        $v = trim((string) @file_get_contents($file, false, null, 0, 64));
        return preg_match(self::PATTERN, $v) === 1 ? $v : null;
    }
}
