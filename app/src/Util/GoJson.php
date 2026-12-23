<?php

declare(strict_types=1);

namespace Tokenlore\Util;

// JSON in the style of Go's encoding/json (json.Marshal), where PHP differs: keys of objects are
// sorted, the characters <, > and & are escaped with lowercase hex digits (Go: u003c, PHP: u003C), and floating-point
// numbers appear without ".0" and with Go exponents. Umlauts and slashes stay readable. Value and structure are the
// same as with json_encode; only the style of individual parts (order of keys, hex digits, numbers) is
// Go's.
final class GoJson
{
    private const FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP;

    private function __construct()
    {
    }

    /**
     * Like json_encode, in Go style. Keys sorted only with $sortKeys (Go always sorts map keys;
     * the server's responses already output their fields in the order of the Go structs).
     */
    public static function encode(mixed $data, bool $sortKeys = false): string
    {
        if ($sortKeys) {
            $data = self::sorted($data);
        }
        return self::normalize(json_encode($data, self::FLAGS));
    }

    /**
     * Sorts the keys of all objects (including nested ones) byte-exactly like sort.Strings. An array with
     * text keys, also "0", "1", …, stays an object; a list stays a list.
     */
    private static function sorted(mixed $v): mixed
    {
        // A stdClass is always an object, even with the keys "0", "1" (which as an array would be a list).
        if ($v instanceof \stdClass) {
            $v = get_object_vars($v);
        } elseif (!is_array($v)) {
            return $v;
        } elseif (array_is_list($v)) {
            return array_map(self::sorted(...), $v);
        }
        ksort($v, SORT_STRING);
        return (object) array_map(self::sorted(...), $v);
    }

    /**
     * One pass over the JSON text, without a regular expression (which hits PCRE limits on long texts without JIT
     * and then returns nothing): strings (in quotes) get the lowercase hex digits, numbers
     * in exponent notation get the Go form. PHP switches to exponent notation below 1e-4 and from 1e15 on
     * and writes "1.0e-7"; Go stays with decimal notation until 1e-6 and below 1e21 (0.00001) and otherwise writes
     * "1e-7" (exponent without leading zero, mantissa without ".0"). PHP writes integer floating-point numbers like Go
     * without ".0" (without JSON_PRESERVE_ZERO_FRACTION).
     */
    private static function normalize(string $json): string
    {
        // PHP writes the escaping of the characters < and > as a hex escape and exponents with a sign (e-7, e+21);
        // if neither occurs, there is nothing to rewrite.
        $hex = '\\' . 'u003';
        if (!str_contains($json, $hex) && !str_contains($json, 'e-') && !str_contains($json, 'e+')) {
            return $json;
        }
        $out = [];
        $copied = 0; // up to this position the text has been copied into $out
        $n = strlen($json);
        $i = 0;
        while (($i += strcspn($json, '"eE', $i)) < $n) {
            if ($json[$i] === '"') {
                // End of the string: the next quote that no backslash escapes.
                $j = $i + 1;
                while (true) {
                    $j += strcspn($json, '"\\', $j);
                    if ($j >= $n || $json[$j] === '"') {
                        break;
                    }
                    $j += 2;
                }
                $text = substr($json, $i, $j - $i + 1);
                if (str_contains($text, $hex)) {
                    $out[] = substr($json, $copied, $i - $copied);
                    $out[] = self::lowerHex($text);
                    $copied = $j + 1;
                }
                $i = $j + 1;
                continue;
            }
            // e or E outside a string: exponent of a number (and not true, false, null).
            $start = $i;
            while ($start > $copied && strpos('0123456789.-', $json[$start - 1]) !== false) {
                $start--;
            }
            $expStart = $i + 1;
            if ($expStart < $n && ($json[$expStart] === '+' || $json[$expStart] === '-')) {
                $expStart++;
            }
            $end = $expStart;
            while ($end < $n && $json[$end] >= '0' && $json[$end] <= '9') {
                $end++;
            }
            if ($start < $i && $end > $expStart && self::isMantissa(substr($json, $start, $i - $start), $sign, $digits)) {
                $out[] = substr($json, $copied, $start - $copied);
                $out[] = self::goExponent($sign, $digits, (int) substr($json, $i + 1, $end - $i - 1));
                $copied = $end;
            }
            $i = max($i + 1, $end);
        }
        $out[] = substr($json, $copied);
        return implode('', $out);
    }

    /** Escaping of the characters < and > in a string with lowercase hex digits; an escaped backslash stays as it is. */
    private static function lowerHex(string $text): string
    {
        $out = '';
        $pos = 0;
        while (($b = strpos($text, '\\', $pos)) !== false) {
            $next = $text[$b + 1] ?? '';
            $code = substr($text, $b + 2, 4);
            if ($next === 'u' && ($code === '003C' || $code === '003E')) {
                $out .= substr($text, $pos, $b - $pos) . '\\' . 'u003' . strtolower($code[3]);
                $pos = $b + 6;
            } else {
                $out .= substr($text, $pos, $b + 2 - $pos);
                $pos = $b + 2;
            }
        }
        return $out . substr($text, $pos);
    }

    /**
     * Is $m the mantissa as PHP writes it (-?, one digit, optionally . and digits)? Then $sign ("-" or "")
     * and $digits (all digits without decimal point) are set.
     */
    private static function isMantissa(string $m, ?string &$sign, ?string &$digits): bool
    {
        $sign = '';
        if ($m !== '' && $m[0] === '-') {
            $sign = '-';
            $m = substr($m, 1);
        }
        if ($m === '' || !ctype_digit($m[0]) || (strlen($m) > 1 && ($m[1] !== '.' || strlen($m) === 2 || !ctype_digit(substr($m, 2))))) {
            return false;
        }
        $digits = $m[0] . substr($m, 2);
        return true;
    }

    // $digits: the digits of the mantissa without decimal point (1 before the point), $exp: power of ten.
    private static function goExponent(string $sign, string $digits, int $exp): string
    {
        $digits = rtrim($digits, '0');
        if ($digits === '') {
            return $sign . '0';
        }
        if ($exp < -6 || $exp >= 21) {
            $mant = $digits[0] . (strlen($digits) > 1 ? '.' . substr($digits, 1) : '');
            return $sign . $mant . 'e' . ($exp < 0 ? '-' : '+') . abs($exp);
        }
        $point = $exp + 1; // digits before the decimal point
        if ($point <= 0) {
            return $sign . '0.' . str_repeat('0', -$point) . $digits;
        }
        if ($point >= strlen($digits)) {
            return $sign . $digits . str_repeat('0', $point - strlen($digits));
        }
        return $sign . substr($digits, 0, $point) . '.' . substr($digits, $point);
    }
}
