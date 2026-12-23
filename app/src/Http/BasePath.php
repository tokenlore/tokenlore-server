<?php

declare(strict_types=1);

namespace Tokenlore\Http;

// The installation path as it stands in the address bar. Request::scriptBase is decoded (/meine zahlen, /zähler); browser,
// plugin and self-fetch need the percent-encoded form (/meine%20zahlen, /z%C3%A4hler). Every address, link, redirect and
// cookie path that contains the installation path takes it from here, so that there is only one spelling.
//
// Not for comparisons with the decoded request and not for SessionCookie::name: a different input there would give the
// session cookie a new name and sign everyone out.
final class BasePath
{
    /**
     * The path of the installation without a slash at the end ("" in the root folder). Only characters that never stand
     * in an address as they are get encoded, with uppercase hex digits like the browser; all others stay unchanged.
     */
    public static function of(Request $r): string
    {
        return (string) preg_replace_callback(
            '/[^\x21\x24\x26-\x3B\x3D\x40-\x5D\x5F\x61-\x7A\x7C\x7E]/',
            static fn(array $m): string => rawurlencode($m[0]),
            $r->scriptBase,
        );
    }

    /** Start address: with index.php only if the request came over it. */
    public static function start(Request $r): string
    {
        return self::of($r) . ($r->viaIndexPhp ? '/index.php' : '/');
    }

    /**
     * Start address as the target of a redirect from the requested address; $indexPhp: the one with index.php.
     *
     * Relative, because a proxy may show the folder under another name or hide it, so that /folder/ does not exist outside:
     * the browser resolves the target against its own address, which is right wherever the page is reachable.
     *
     * Absolute where a relative target can be wrong: for /folder without a slash at the end (no relative address leads into
     * the folder), if the folder is not in the address, and with more than two segments. No page of the website lies that
     * deep, so a proxy (nginx) has probably turned the %2F of a model name into a slash, and the browser's address has
     * fewer segments than the one here.
     */
    public static function startFrom(Request $r, bool $indexPhp): string
    {
        $file = $indexPhp ? 'index.php' : '';
        $tail = self::tail($r) ?? [];
        if ($tail === [] || count(array_filter($tail, static fn(string $s): bool => $s !== '')) > 2) {
            return self::of($r) . '/' . $file;
        }
        $up = count($tail) - ($r->viaIndexPhp ? 0 : 1);
        return ($up === 0 ? './' : str_repeat('../', $up)) . $file;
    }

    /**
     * The segments of the address behind the installation path (and behind index.php), not decoded: [""] for /folder/, [] for
     * /folder. Null if the installation path is not in the address (or the address is missing).
     *
     * @return list<string>|null
     */
    public static function tail(Request $r): ?array
    {
        $rawPath = self::splitUri($r->rawUri)[0];
        $expected = $r->scriptBase . ($r->viaIndexPhp ? '/index.php' : '');
        $segments = explode('/', $rawPath);
        $length = count(explode('/', $expected));
        if ($rawPath === '' || rawurldecode(implode('/', array_slice($segments, 0, $length))) !== $expected) {
            return null;
        }
        return array_slice($segments, $length);
    }

    /**
     * Path (not decoded) and query (unchanged) of the address, without fragment and host. A query with
     * characters outside the ASCII printable characters does not go into the Location header and is dropped.
     *
     * @return array{string, string}
     */
    public static function splitUri(string $uri): array
    {
        if (preg_match('#^[A-Za-z][A-Za-z0-9+.-]*://[^/?\#]*#', $uri, $m) === 1) {
            $uri = substr($uri, strlen($m[0]));
        }
        [$path, $query] = explode('?', explode('#', $uri, 2)[0], 2) + [1 => ''];
        return [$path, preg_match('/^[\x21-\x7E]*\z/', $query) === 1 ? $query : ''];
    }
}
