<?php

declare(strict_types=1);

namespace Tokenlore\Util;

// Read Content-Type like mime.ParseMediaType in the Go server: the type must consist of two tokens, and the
// parameters must be correct as a whole. A broken parameter ("application/json; charset", "…;;") makes the
// entire value invalid, even if the type is correct. Nobody needs the parameter values and they are not
// output; the continuation rules per RFC 2231 (name*0=…) can never cause an error in Go.
final class MediaType
{
    // tspecials per RFC 2045 (Go: isTSpecial).
    private const TSPECIAL = '()<>@,;:\\"/[]?=';

    // Whitespace like unicode.IsSpace in Go (the value is a byte string): the ASCII characters \t \n \v \f \r and space
    // (in code) as well as NEL, NBSP and the Z characters (Unicode separators) beyond ASCII as UTF-8 bytes.
    private const UNICODE_SPACES = [
        "\xC2\x85", "\xC2\xA0", "\xE1\x9A\x80", "\xE2\x80\x80", "\xE2\x80\x81", "\xE2\x80\x82", "\xE2\x80\x83",
        "\xE2\x80\x84", "\xE2\x80\x85", "\xE2\x80\x86", "\xE2\x80\x87", "\xE2\x80\x88", "\xE2\x80\x89", "\xE2\x80\x8A",
        "\xE2\x80\xA8", "\xE2\x80\xA9", "\xE2\x80\xAF", "\xE2\x81\x9F", "\xE3\x80\x80",
    ];

    private function __construct()
    {
    }

    /**
     * The media type in lowercase without parameters (e.g. "application/json"), or null if Go
     * ParseMediaType would give an error. Lowercasing only for ASCII; Go also maps individual Unicode characters
     * (such as İ) to ASCII, that would be a type no client sends.
     */
    public static function parse(string $v): ?string
    {
        $semi = strpos($v, ';');
        $base = $semi === false ? $v : substr($v, 0, $semi);
        $type = strtolower(self::trim($base));
        if (!self::validType($type)) {
            return null;
        }

        $seen = [];
        $v = substr($v, strlen($base));
        while ($v !== '') {
            $v = self::trimLeft($v);
            if ($v === '') {
                break;
            }
            [$key, $value, $rest] = self::consumeParam($v);
            if ($key === '') {
                // A single semicolon at the end is allowed, everything else is an error.
                if (self::trim($rest) === ';') {
                    break;
                }
                return null;
            }
            // Duplicate names are wrong, but are accepted when the value is the same.
            if (array_key_exists($key, $seen) && $seen[$key] !== $value) {
                return null;
            }
            $seen[$key] = $value;
            $v = $rest;
        }
        return $type;
    }

    // checkMediaTypeDisposition: one token, or two separated by a slash, nothing else.
    private static function validType(string $s): bool
    {
        [$type, $rest] = self::consumeToken($s);
        if ($type === '') {
            return false;
        }
        if ($rest === '') {
            return true;
        }
        if ($rest[0] !== '/') {
            return false;
        }
        [$sub, $rest] = self::consumeToken(substr($rest, 1));
        return $sub !== '' && $rest === '';
    }

    /** @return array{string, string, string} name (lowercase), value, rest; name empty on error (then rest is the input) */
    private static function consumeParam(string $v): array
    {
        $rest = self::trimLeft($v);
        if ($rest === '' || $rest[0] !== ';') {
            return ['', '', $v];
        }
        $rest = self::trimLeft(substr($rest, 1));
        [$param, $rest] = self::consumeToken($rest);
        $param = strtolower($param);
        if ($param === '') {
            return ['', '', $v];
        }
        $rest = self::trimLeft($rest);
        if ($rest === '' || $rest[0] !== '=') {
            return ['', '', $v];
        }
        $rest = self::trimLeft(substr($rest, 1));
        [$value, $rest2] = self::consumeValue($rest);
        if ($value === '' && $rest2 === $rest) {
            return ['', '', $v];
        }
        return [$param, $value, $rest2];
    }

    /** @return array{string, string} value (token or quoted-string) and rest */
    private static function consumeValue(string $v): array
    {
        if ($v === '') {
            return ['', ''];
        }
        if ($v[0] !== '"') {
            return self::consumeToken($v);
        }
        $out = '';
        $n = strlen($v);
        for ($i = 1; $i < $n; $i++) {
            $c = $v[$i];
            if ($c === '"') {
                return [$out, substr($v, $i + 1)];
            }
            // Escaped special character; a backslash in front of something else stays (MSIE paths).
            if ($c === '\\' && $i + 1 < $n && strpos(self::TSPECIAL, $v[$i + 1]) !== false) {
                $out .= $v[++$i];
                continue;
            }
            if ($c === "\r" || $c === "\n") {
                return ['', $v];
            }
            $out .= $c;
        }
        // The closing quote is missing.
        return ['', $v];
    }

    /** @return array{string, string} the token at the start and the rest */
    private static function consumeToken(string $v): array
    {
        $n = strlen($v);
        for ($i = 0; $i < $n; $i++) {
            $c = ord($v[$i]);
            if ($c <= 0x20 || $c >= 0x7F || strpos(self::TSPECIAL, $v[$i]) !== false) {
                break;
            }
        }
        return [substr($v, 0, $i), substr($v, $i)];
    }

    // By hand instead of with regex: with long runs of whitespace PCRE hits its limits or works quadratically.
    private static function trimLeft(string $s): string
    {
        $i = 0;
        $n = strlen($s);
        while ($i < $n) {
            if (strpos("\t\n\v\f\r ", $s[$i]) !== false) {
                $i++;
                continue;
            }
            foreach (self::UNICODE_SPACES as $u) {
                if (substr_compare($s, $u, $i, strlen($u)) === 0) {
                    $i += strlen($u);
                    continue 2;
                }
            }
            break;
        }
        return $i === 0 ? $s : substr($s, $i);
    }

    private static function trim(string $s): string
    {
        $s = self::trimLeft($s);
        $end = strlen($s);
        while ($end > 0) {
            if (strpos("\t\n\v\f\r ", $s[$end - 1]) !== false) {
                $end--;
                continue;
            }
            foreach (self::UNICODE_SPACES as $u) {
                $len = strlen($u);
                if ($end >= $len && substr_compare($s, $u, $end - $len, $len) === 0) {
                    $end -= $len;
                    continue 2;
                }
            }
            break;
        }
        return substr($s, 0, $end);
    }
}
