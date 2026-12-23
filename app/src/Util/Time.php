<?php

declare(strict_types=1);

namespace Tokenlore\Util;

// Points in time for JSON responses: RFC 3339 in UTC like Go's time.Time.
final class Time
{
    /** From Unix milliseconds; fractional seconds only if present, without trailing zeros. */
    public static function isoMs(int $ms): string
    {
        $frac = (($ms % 1000) + 1000) % 1000;
        $s = gmdate('Y-m-d\TH:i:s', intdiv($ms - $frac, 1000));
        return $s . ($frac === 0 ? '' : '.' . rtrim(sprintf('%03d', $frac), '0')) . 'Z';
    }

    /** From Unix seconds. */
    public static function isoSec(int $sec): string
    {
        return gmdate('Y-m-d\TH:i:s', $sec) . 'Z';
    }
}
