<?php

declare(strict_types=1);

namespace Tokenlore\Util;

// Server version from the VERSION file in the installation directory (part of the package, see DistBuilder).
// If it is missing or contains something other than x.y.z, the version is unknown (null).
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
