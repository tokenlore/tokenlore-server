<?php

declare(strict_types=1);

namespace Tokenlore\RateLimit;

// Key of a client IP for the rate limits (like limitKey, aggregateKey and normalizeAddr in
// internal/httpapi/clientip.go). The only place where IP addresses are shortened.
//
// Every method normalizes on its own, even if Request::clientIp already did: zone (%eth0)
// off, IPv4-in-IPv6 (::ffff:a.b.c.d) becomes IPv4 (like Go WithZone("").Unmap()). Otherwise all
// IPv4 addresses behind a dual-stack socket would land in the same "/64" (::/64).
final class IpKey
{
    private function __construct()
    {
    }

    // Normal form of the address (also for Request::clientIp); null for unreadable.
    public static function normalize(string $ip): ?string
    {
        $packed = self::pack($ip);
        return $packed === null ? null : self::text($packed);
    }

    // Key per IP: IPv4 in full, IPv6 shortened to the /64 prefix (rotation in your own prefix brings
    // nothing), e.g. "2001:db8:1:2::/64". Unreadable stays as it is.
    public static function perIp(string $ip): string
    {
        $packed = self::pack($ip);
        if ($packed === null) {
            return $ip;
        }
        return strlen($packed) === 16 ? self::prefix($packed, 64) : self::text($packed);
    }

    // Key of the aggregate limit: the /48 prefix of an IPv6 address; IPv4 has no second level (null).
    public static function aggregate(string $ip): ?string
    {
        $packed = self::pack($ip);
        return $packed !== null && strlen($packed) === 16 ? self::prefix($packed, 48) : null;
    }

    // Binary form (4 or 16 bytes) without zone, IPv4-in-IPv6 as IPv4; null for unreadable.
    private static function pack(string $ip): ?string
    {
        $ip = explode('%', $ip, 2)[0];
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $packed = inet_pton($ip);
        if ($packed === false) {
            return null;
        }
        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            $packed = substr($packed, 12);
        }
        return $packed;
    }

    private static function prefix(string $packed, int $bits): string
    {
        $keep = intdiv($bits, 8);
        return self::text(substr($packed, 0, $keep) . str_repeat("\0", 16 - $keep)) . '/' . $bits;
    }

    private static function text(string $packed): string
    {
        $text = inet_ntop($packed);
        if ($text === false) {
            throw new \LogicException('inet_ntop failed on a valid address.');
        }
        return $text;
    }
}
