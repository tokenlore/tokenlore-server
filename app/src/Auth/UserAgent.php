<?php

declare(strict_types=1);

namespace Tokenlore\Auth;

// Kurze Beschreibung eines User-Agents für die Liste der Web-Anmeldungen: Browser und System, nur Namen aus den
// Listen unten (nie Text aus der Kopfzeile selbst). Unbekanntes bleibt leer. Gespeichert wird nur das Ergebnis.
final class UserAgent
{
    /** Erkennungsmerkmal => Name; die Reihenfolge zählt (Edge und Opera nennen sich auch Chrome, Chrome auch Safari). */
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
     * iPhone und iPad nennen sich auch „Mac OS X“, Android auch „Linux“. Safari auf dem iPad meldet ab iPadOS 13
     * standardmäßig die Desktop-Kennung und erscheint deshalb als „Safari auf macOS“.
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
        // „Version/“ allein ist kein Safari (auch Opera Mini u. a. tragen es); Safari nennt sich zusätzlich „Safari/“.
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
