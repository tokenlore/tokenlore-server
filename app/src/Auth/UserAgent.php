<?php

declare(strict_types=1);

namespace Tokenlore\Auth;

// Short description of a user agent for the list of web sign-ins: browser and system, only names from the
// lists below (never text from the header line itself). Unknown stays empty. Only the result is stored.
final class UserAgent
{
    /** Recognition mark => name; the order counts (Edge and Opera also call themselves Chrome, Chrome also Safari). */
    private const BROWSERS = [
        'Edg/' => 'Edge', 'EdgA/' => 'Edge', 'EdgiOS/' => 'Edge',
        'OPR/' => 'Opera', 'OPiOS/' => 'Opera',
        'Vivaldi/' => 'Vivaldi',
        'SamsungBrowser/' => 'Samsung Internet',
        'Firefox/' => 'Firefox', 'FxiOS/' => 'Firefox',
        'Chrome/' => 'Chrome', 'CriOS/' => 'Chrome', 'Chromium/' => 'Chromium',
        'Version/' => 'Safari',
        'curl/' => 'curl',
    ];

    /**
     * iPhone and iPad also call themselves "Mac OS X", Android also "Linux". From iPadOS 13 on, Safari on the iPad
     * reports the desktop identifier by default and therefore appears as "Safari on macOS".
     */
    private const SYSTEMS = [
        'iPhone' => 'iOS', 'iPad' => 'iPadOS', 'iPod' => 'iOS',
        'Android' => 'Android',
        'Windows' => 'Windows',
        'CrOS' => 'ChromeOS',
        'Macintosh' => 'macOS', 'Mac OS X' => 'macOS',
        'Linux' => 'Linux', 'X11' => 'Linux',
    ];

    /** @return array{browser:string,system:string} */
    public static function describe(?string $header): array
    {
        $ua = substr($header ?? '', 0, 1024);
        $browser = self::first($ua, self::BROWSERS);
        // "Version/" alone is not Safari (Opera Mini and others carry it too); Safari also calls itself "Safari/".
        if ($browser === 'Safari' && !str_contains($ua, 'Safari/')) {
            $browser = '';
        }
        return ['browser' => $browser, 'system' => self::first($ua, self::SYSTEMS)];
    }

    /** @param array<string,string> $marks */
    private static function first(string $ua, array $marks): string
    {
        foreach ($marks as $mark => $name) {
            if (str_contains($ua, $mark)) {
                return $name;
            }
        }
        return '';
    }
}
