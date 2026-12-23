<?php

declare(strict_types=1);

namespace Tokenlore\Config;

use Tokenlore\Http\BasePath;
use Tokenlore\Http\Request;

// Public address of the server, as it appears in the pairing command for the plugin.
final class BaseUrl
{
    private const HOST = '/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*|\[[0-9a-f:.]+\])(?::(\d{1,5}))?\z/';

    /**
     * The stored public address (setting "public_url") takes precedence; without it the detected one applies.
     * Without a trailing slash.
     */
    public static function effective(Request $r, ?string $storedUrl, bool $trustProxy): string
    {
        $stored = rtrim(trim($storedUrl ?? ''), '/');
        return $stored !== '' ? $stored : self::detect($r, $trustProxy);
    }

    /**
     * Determines the address from host, HTTPS detection and the path of index.php, e.g.
     * https://example.de/tokenlore, when called via index.php/… with …/tokenlore/index.php; percent-encoded like in the
     * browser (Http\BasePath).
     * X-Forwarded-Proto and X-Forwarded-Host only count with trustProxy. An invalid host
     * (header injection) gives localhost; the address can be corrected in the settings.
     */
    public static function detect(Request $r, bool $trustProxy): string
    {
        $https = $r->isHttps($trustProxy);
        $candidates = [$r->header('host') ?? ''];
        if ($trustProxy) {
            array_unshift($candidates, self::lastEntry($r->header('x-forwarded-host') ?? ''));
        }
        $host = 'localhost';
        foreach ($candidates as $candidate) {
            $candidate = strtolower(trim($candidate));
            if (preg_match(self::HOST, $candidate, $m) && (!isset($m[1]) || (int) $m[1] <= 65535)) {
                $host = $candidate;
                break;
            }
        }
        // Default ports are dropped.
        $host = preg_replace($https ? '/:443\z/' : '/:80\z/', '', $host) ?? $host;
        return ($https ? 'https' : 'http') . '://' . $host . BasePath::of($r) . ($r->viaIndexPhp ? '/index.php' : '');
    }

    private static function lastEntry(string $list): string
    {
        $i = strrpos($list, ',');
        return $i === false ? $list : substr($list, $i + 1);
    }
}
