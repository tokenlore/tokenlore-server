<?php

declare(strict_types=1);

namespace Tokenlore\Handlers;

use stdClass;

// Strict reading of a JSON body like decodeStrict in the Go server (encoding/json with DisallowUnknownFields):
// exactly one object, only known fields with the expected type, no content after it. The only reader
// of this kind; all handlers use it.
final class StrictJson
{
    /**
     * Reads exactly one JSON object. Field names are case-insensitive (like Go), null and missing
     * fields are left out, `null` as the body is an empty object. Invalid UTF-8 is replaced, as in Go, by
     * U+FFFD. Errors: 'syntax' (no JSON or surplus content), 'unknown' (unknown field)
     * or 'type' (wrong type; $field is the field or '' for the whole body); the first error counts.
     *
     * @param array<string,string> $spec field => 'string' | 'int' | 'bool' | 'string[]' (JSON list of text only)
     * @return array{0: array<string,mixed>|null, 1: ?string, 2: string} values, error kind, field
     */
    public static function decode(string $body, array $spec): array
    {
        try {
            // Without JSON_BIGINT_AS_STRING: numbers that are too large become float and thus a type error (like Go), never text.
            $v = json_decode($body, false, 512, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (\JsonException) {
            return [null, 'syntax', ''];
        }
        if ($v === null) {
            return [[], null, ''];
        }
        if (!$v instanceof stdClass) {
            return [null, 'type', ''];
        }
        $lower = [];
        foreach ($spec as $name => $_) {
            $lower[strtolower($name)] = $name;
        }
        $out = [];
        $err = null;
        foreach (get_object_vars($v) as $key => $value) {
            $name = isset($spec[$key]) ? $key : ($lower[strtolower((string) $key)] ?? null);
            if ($name === null) {
                $err ??= [null, 'unknown', ''];
                continue;
            }
            if ($value === null) {
                continue;
            }
            $ok = match ($spec[$name]) {
                'string' => is_string($value),
                'int' => is_int($value),
                'bool' => is_bool($value),
                'string[]' => is_array($value) && array_is_list($value) && $value === array_filter($value, 'is_string'),
                default => false,
            };
            if (!$ok) {
                $err ??= [null, 'type', $name];
                continue;
            }
            $out[$name] = $value;
        }
        return $err ?? [$out, null, ''];
    }

    /**
     * Short form for bodies of text only: returns all $fields (missing or null: ''); null on any format error.
     *
     * @param list<string> $fields
     * @return array<string,string>|null
     */
    public static function strings(string $body, array $fields): ?array
    {
        [$v] = self::decode($body, array_fill_keys($fields, 'string'));
        return $v === null ? null : array_merge(array_fill_keys($fields, ''), $v);
    }
}
