<?php

declare(strict_types=1);

namespace Tokenlore\Protocol;

// Checks plugin data like https://github.com/tokenlore/tokenlore/blob/main/protocol/validate.go: same rules, limits and error texts.
// Input is decoded JSON arrays (json_decode(..., true)). Return: null = valid, otherwise the error text.
// Exception: the signed content lines (requestLine, errorLine, dayLine) come as stdClass and return [path, message].
//
// Go enforces types right away when decoding into its structures; PHP does not. This check therefore stands
// before the value rules and reports "<field>: wrong type or number out of range", the text of the Go decoder
// (internal/ingest/decode.go) with the field name in front, so the caller can split off the path
// like with the other messages. A missing field or null counts as a zero value ("", 0, false) as in Go. Number fields must
// be integers (Go rejects 1.0 as well); an integer outside int64 arrives in PHP as a float and thus
// fails. Unknown fields are checked by the decoder, not by this class.
final class Validator
{
    public const TYPE_ERROR = 'wrong type or number out of range';

    /** @var list<string>|null */
    private static ?array $zones = null;

    // Content lines (section "Content line" in protocol/doc.md). They come from the plugin's archive and are
    // signed; the server reads them from exactly the delivered text z (json_decode to stdClass, so that {} and []
    // differ). The checks return null or [path under z, message]; paths contain only fixed
    // field names, never keys or values from the line.

    /** Fields of a request: type and whether it is required. */
    private const REQUEST_LINE = [
        'kind' => ['string', true], 'request_id' => ['string', true], 'message_id' => ['string', true],
        'session_id' => ['string', true], 'uuid' => ['string', false], 'parent_uuid' => ['string', false],
        'ts' => ['string', true], 'utc_offset_min' => ['int', true], 'model' => ['string', true],
        'requested_model' => ['string', false], 'effort' => ['string', false], 'entrypoint' => ['string', false],
        'cc_version' => ['string', false], 'stop_reason' => ['string', false], 'subagent' => ['bool', true],
        'tools' => ['object', false], 'account_id' => ['string', false], 'prompt_cache_requested' => ['string', false],
        'tool_input_stream_ms' => ['int', false], 'thinking_duration_ms' => ['int', false],
        'attribution_plugin' => ['string', false], 'attribution_agent' => ['string', false],
        'cache_miss_reason' => ['string', false], 'usage' => ['object', true],
    ];

    /** Fields of an error line (section "Content line: error"). */
    private const ERROR_LINE = [
        'kind' => ['string', true], 'request_id' => ['string', true], 'message_id' => ['string', true],
        'session_id' => ['string', true], 'uuid' => ['string', false], 'parent_uuid' => ['string', false],
        'ts' => ['string', true], 'utc_offset_min' => ['int', true], 'entrypoint' => ['string', false],
        'cc_version' => ['string', false], 'subagent' => ['bool', true], 'account_id' => ['string', false],
        'api_error_status' => ['int', false], 'error' => ['string', false], 'rate_limit_type' => ['string', false],
        'limit_status' => ['string', false], 'overage_status' => ['string', false], 'is_using_overage' => ['bool', false],
        'resets_at' => ['int', false],
    ];

    /** Optional texts of a request per pattern. */
    private const REQUEST_TEXTS = [
        Limits::MODEL_PATTERN => ['requested_model'],
        Limits::STOP_PATTERN => ['effort', 'entrypoint', 'stop_reason', 'prompt_cache_requested', 'cache_miss_reason'],
        Limits::VERSION_PATTERN => ['cc_version'],
        Limits::ATTRIBUTION_PATTERN => ['attribution_plugin', 'attribution_agent'],
    ];

    /** Optional texts of an error line per pattern. */
    private const ERROR_TEXTS = [
        Limits::STOP_PATTERN => ['entrypoint', 'error', 'rate_limit_type', 'limit_status', 'overage_status'],
        Limits::VERSION_PATTERN => ['cc_version'],
    ];

    /** New values of a request (feature request_details); if one is missing, it is null. */
    public const REQUEST_DETAILS = [
        'prompt_cache_requested', 'tool_input_stream_ms', 'thinking_duration_ms', 'attribution_plugin',
        'attribution_agent', 'cache_miss_reason',
    ];

    /** Read values of an error line except head, subagent and account_id; if one is missing, it is null. */
    public const ERROR_VALUES = [
        'api_error_status', 'error', 'rate_limit_type', 'limit_status', 'overage_status', 'is_using_overage', 'resets_at',
    ];

    /** Fields of a history day. */
    private const DAY_LINE = [
        'kind' => ['string', true], 'date' => ['string', true], 'models' => ['object', false],
        'activity' => ['object', false], 'complete_before' => ['string', false],
    ];

    /**
     * Count values of a request and their path in usage (table "Counters"); if a value is missing, 0 applies.
     * The limit is MAX_TOKENS_PER_FIELD, for web_search and web_fetch MAX_COUNT_PER_FIELD.
     */
    public const USAGE_COUNTS = [
        'input' => ['input_tokens'],
        'output' => ['output_tokens'],
        'cache_create' => ['cache_creation_input_tokens'],
        'cache_read' => ['cache_read_input_tokens'],
        'cache_1h' => ['cache_creation', 'ephemeral_1h_input_tokens'],
        'cache_5m' => ['cache_creation', 'ephemeral_5m_input_tokens'],
        'thinking' => ['output_tokens_details', 'thinking_tokens'],
        'web_search' => ['server_tool_use', 'web_search_requests'],
        'web_fetch' => ['server_tool_use', 'web_fetch_requests'],
    ];

    /**
     * Checks the content line of a request and reads its values.
     *
     * $out on success: kind ('request'), message_id, request_id, session_id, ts (text), ts_ms (milliseconds since
     * 1970, UTC), utc_offset_min, model, the count values from USAGE_COUNTS, stop_reason and account_id ('' if not there),
     * subagent, tools (name => count), extra (remaining top-level keys of usage with a number or text,
     * in alphabetical order, at most MAX_EXTRA_FIELDS) and the values from REQUEST_DETAILS (null if not there).
     *
     * @param mixed $o decoded line; $nowMs is the server's clock in milliseconds
     * @param array<string, mixed>|null $out
     * @return array{0: string, 1: string}|null
     */
    public static function requestLine(mixed $o, int $nowMs, ?array &$out = null): ?array
    {
        $out = null;
        $err = self::lineShape($o, 'request', self::REQUEST_LINE);
        if ($err !== null) {
            return $err;
        }
        $v = get_object_vars($o);
        $err = self::head($v, $nowMs, $head);
        if ($err === null && !self::matches(Limits::MODEL_PATTERN, $v['model'])) {
            $err = ['model', 'invalid'];
        }
        $err ??= self::optionalTexts($v, self::REQUEST_TEXTS)
            ?? self::optionalRange($v, 'tool_input_stream_ms', 0, Limits::MAX_DURATION_MS)
            ?? self::optionalRange($v, 'thinking_duration_ms', 0, Limits::MAX_DURATION_MS);
        if ($err !== null) {
            return $err;
        }
        $tools = [];
        if (isset($v['tools'])) {
            $tools = get_object_vars($v['tools']);
            if (count($tools) > Limits::MAX_TOOLS) {
                return ['tools', 'more than ' . Limits::MAX_TOOLS . ' tools'];
            }
            foreach ($tools as $name => $n) {
                // PHP turns keys like "123" into integers; in JSON they are texts.
                if (!self::matches(Limits::TOOL_PATTERN, (string) $name) || !is_int($n) || $n < 1 || $n > Limits::MAX_COUNT_PER_FIELD) {
                    return ['tools', 'invalid tool'];
                }
            }
        }
        $count = 0;
        $err = self::usageError($v['usage'], 1, $count);
        if ($err !== null) {
            return ['usage', $err];
        }
        $usage = $v['usage'];
        $numbers = [];
        foreach (self::USAGE_COUNTS as $name => $path) {
            [$present, $x] = self::pathValue($usage, $path);
            $max = in_array($name, ['web_search', 'web_fetch'], true) ? Limits::MAX_COUNT_PER_FIELD : Limits::MAX_TOKENS_PER_FIELD;
            if ($present && (!is_int($x) || $x < 0 || $x > $max)) {
                return ['usage.' . implode('.', $path), 'not an integer in the allowed range'];
            }
            $numbers[$name] = $present ? $x : 0;
        }
        $extra = [];
        $counted = array_map(static fn(array $p): string => $p[0], array_filter(self::USAGE_COUNTS, static fn(array $p): bool => count($p) === 1));
        foreach (get_object_vars($usage) as $k => $x) {
            $k = (string) $k;
            if (!in_array($k, $counted, true) && (is_int($x) || is_float($x) || is_string($x))) {
                $extra[$k] = $x;
            }
        }
        ksort($extra, SORT_STRING);
        $extra = array_slice($extra, 0, Limits::MAX_EXTRA_FIELDS, true);

        $out = ['kind' => 'request'] + $head + ['model' => $v['model']] + $numbers + [
            'stop_reason' => $v['stop_reason'] ?? '', 'subagent' => $v['subagent'], 'tools' => $tools,
            'account_id' => $v['account_id'] ?? '', 'extra' => $extra,
        ] + self::values($v, self::REQUEST_DETAILS);
        return null;
    }

    /**
     * Checks the content line of an API error and reads its values.
     *
     * $out on success: kind ('error'), message_id, request_id, session_id, ts, ts_ms, utc_offset_min as with
     * requestLine, subagent, account_id ('' if not there) and the values from ERROR_VALUES (null if not there).
     *
     * @param mixed $o decoded line; $nowMs is the server's clock in milliseconds
     * @param array<string, mixed>|null $out
     * @return array{0: string, 1: string}|null
     */
    public static function errorLine(mixed $o, int $nowMs, ?array &$out = null): ?array
    {
        $out = null;
        $err = self::lineShape($o, 'error', self::ERROR_LINE);
        if ($err !== null) {
            return $err;
        }
        $v = get_object_vars($o);
        $err = self::head($v, $nowMs, $head)
            ?? self::optionalTexts($v, self::ERROR_TEXTS)
            ?? self::optionalRange($v, 'api_error_status', Limits::MIN_API_ERROR_STATUS, Limits::MAX_API_ERROR_STATUS)
            ?? self::optionalRange($v, 'resets_at', 0, Limits::MAX_RESETS_AT);
        if ($err !== null) {
            return $err;
        }
        $out = ['kind' => 'error'] + $head + ['subagent' => $v['subagent'], 'account_id' => $v['account_id'] ?? '']
            + self::values($v, self::ERROR_VALUES);
        return null;
    }

    /**
     * Head of a request or error line: identifiers (request_id may be empty, uuid, parent_uuid and account_id
     * only if there), ts and utc_offset_min. $head on success: message_id, request_id, session_id, ts (text), ts_ms
     * (milliseconds since 1970, UTC) and utc_offset_min.
     *
     * @param array<string, mixed> $v
     * @param array<string, mixed>|null $head
     * @return array{0: string, 1: string}|null
     */
    private static function head(array $v, int $nowMs, ?array &$head): ?array
    {
        $head = null;
        foreach (['message_id', 'session_id'] as $f) {
            if (!self::matches(Limits::ID_PATTERN, $v[$f])) {
                return [$f, 'invalid'];
            }
        }
        if ($v['request_id'] !== '' && !self::matches(Limits::ID_PATTERN, $v['request_id'])) {
            return ['request_id', 'invalid'];
        }
        $err = self::optionalTexts($v, [Limits::ID_PATTERN => ['uuid', 'parent_uuid', 'account_id']]);
        if ($err !== null) {
            return $err;
        }
        $ts = self::matches(Limits::TS_PATTERN, $v['ts']) ? self::parseTimestamp($v['ts']) : null;
        if ($ts === null) {
            return ['ts', 'invalid'];
        }
        if ($ts[0] < Limits::EARLIEST_UNIX) {
            return ['ts', 'before 2024'];
        }
        if (self::isAfter($ts, $nowMs + Limits::MAX_FUTURE_SKEW_MS)) {
            return ['ts', 'in the future'];
        }
        if ($v['utc_offset_min'] < -Limits::MAX_UTC_OFFSET_MIN || $v['utc_offset_min'] > Limits::MAX_UTC_OFFSET_MIN) {
            return ['utc_offset_min', 'outside ±14 h'];
        }
        $head = [
            'message_id' => $v['message_id'], 'request_id' => $v['request_id'], 'session_id' => $v['session_id'],
            'ts' => $v['ts'], 'ts_ms' => $ts[0] * 1000 + intdiv($ts[1], 1_000_000), 'utc_offset_min' => $v['utc_offset_min'],
        ];
        return null;
    }

    /**
     * Optional texts: missing or matching their pattern.
     *
     * @param array<string, mixed> $v
     * @param array<string, list<string>> $byPattern pattern => fields
     * @return array{0: string, 1: string}|null
     */
    private static function optionalTexts(array $v, array $byPattern): ?array
    {
        foreach ($byPattern as $pattern => $fields) {
            foreach ($fields as $f) {
                if (isset($v[$f]) && !self::matches($pattern, $v[$f])) {
                    return [$f, 'invalid'];
                }
            }
        }
        return null;
    }

    /**
     * Optional integer: missing or within $lo – $hi.
     *
     * @param array<string, mixed> $v
     * @return array{0: string, 1: string}|null
     */
    private static function optionalRange(array $v, string $f, int $lo, int $hi): ?array
    {
        return isset($v[$f]) && ($v[$f] < $lo || $v[$f] > $hi) ? [$f, 'out of range'] : null;
    }

    /**
     * The values $fields from $v, null for missing ones.
     *
     * @param array<string, mixed> $v
     * @param list<string> $fields
     * @return array<string, mixed>
     */
    private static function values(array $v, array $fields): array
    {
        $out = [];
        foreach ($fields as $f) {
            $out[$f] = $v[$f] ?? null;
        }
        return $out;
    }

    /**
     * Checks the content line of a history day and reads its values.
     *
     * $out on success: date, models (model => tokens, empty if not there), activity (messages, sessions, tool_calls
     * or null) and complete_before (text or null).
     *
     * @param mixed $o decoded line
     * @param array<string, mixed>|null $out
     * @return array{0: string, 1: string}|null
     */
    public static function dayLine(mixed $o, int $nowMs, ?array &$out = null): ?array
    {
        $out = null;
        $err = self::lineShape($o, 'day', self::DAY_LINE);
        if ($err !== null) {
            return $err;
        }
        $v = get_object_vars($o);
        $err = self::checkLegacyDate($v['date'], $nowMs);
        if ($err !== null) {
            return ['date', substr($err, strlen('date: '))];
        }
        if (!isset($v['models']) && !isset($v['activity'])) {
            return ['', 'models or activity missing'];
        }
        $models = [];
        if (isset($v['models'])) {
            $models = get_object_vars($v['models']);
            if (count($models) > Limits::MAX_LEGACY_MODELS) {
                return ['models', 'more than ' . Limits::MAX_LEGACY_MODELS . ' models'];
            }
            foreach ($models as $name => $tokens) {
                if (!self::matches(Limits::MODEL_PATTERN, (string) $name) || !is_int($tokens) || $tokens < 0 || $tokens > Limits::MAX_LEGACY_NUMBER) {
                    return ['models', 'invalid model'];
                }
            }
        }
        $activity = null;
        if (isset($v['activity'])) {
            $a = get_object_vars($v['activity']);
            $fields = ['messages', 'sessions', 'tool_calls'];
            if (array_diff(array_map('strval', array_keys($a)), $fields) !== []) {
                return ['activity', 'unknown field'];
            }
            foreach ($fields as $f) {
                if (!array_key_exists($f, $a)) {
                    return ["activity.$f", 'missing'];
                }
                if (!is_int($a[$f]) || $a[$f] < 0 || $a[$f] > Limits::MAX_LEGACY_NUMBER) {
                    return ["activity.$f", 'out of range'];
                }
                $activity[$f] = $a[$f];
            }
        }
        if (isset($v['complete_before'])) {
            $err = self::legacyCompleteBefore($v['complete_before']);
            if ($err !== null) {
                return ['complete_before', $err];
            }
        }
        $out = ['date' => $v['date'], 'models' => $models, 'activity' => $activity, 'complete_before' => $v['complete_before'] ?? null];
        return null;
    }

    /**
     * Shape of a content line: an object, kind as expected, only keys from $spec, required fields present, every value of
     * the right type (null is never allowed: optional fields are missing entirely).
     *
     * @param array<string, array{0: string, 1: bool}> $spec
     * @return array{0: string, 1: string}|null
     */
    private static function lineShape(mixed $o, string $kind, array $spec): ?array
    {
        if (!$o instanceof \stdClass) {
            return ['', 'not a JSON object'];
        }
        $v = get_object_vars($o);
        if (!array_key_exists('kind', $v) || $v['kind'] !== $kind) {
            return ['kind', 'not ' . $kind];
        }
        foreach ($v as $k => $_) {
            if (!isset($spec[(string) $k])) {
                // Never repeat the name from the line.
                return ['', 'unknown field'];
            }
        }
        foreach ($spec as $f => [$type, $required]) {
            if (!array_key_exists($f, $v)) {
                if ($required) {
                    return [$f, 'missing'];
                }
                continue;
            }
            $x = $v[$f];
            $ok = match ($type) {
                'string' => is_string($x),
                'int' => is_int($x),
                'bool' => is_bool($x),
                'object' => $x instanceof \stdClass,
            };
            if (!$ok) {
                return [$f, self::TYPE_ERROR];
            }
        }
        return null;
    }

    /**
     * Value under $path in $usage: [true, value] if every step is an object with this key (also with value
     * null), otherwise [false, null].
     *
     * @param list<string> $path
     * @return array{0: bool, 1: mixed}
     */
    private static function pathValue(\stdClass $usage, array $path): array
    {
        $node = $usage;
        foreach ($path as $key) {
            if (!$node instanceof \stdClass || !property_exists($node, $key)) {
                return [false, null];
            }
            $node = $node->{$key};
        }
        return [true, $node];
    }

    /**
     * Limits of usage (table "Limits"): objects and lists at most USAGE_MAX_DEPTH levels deep (usage is
     * level 1), at most USAGE_MAX_VALUES values below usage, keys per EXTRA_KEY, lists at most
     * USAGE_MAX_LIST entries; values a finite number, true, false, null, text up to MAX_EXTRA_STRING characters without
     * control and format characters, object or list.
     */
    private static function usageError(\stdClass|array $node, int $depth, int &$count): ?string
    {
        if (is_array($node) && count($node) > Limits::USAGE_MAX_LIST) {
            return 'list with more than ' . Limits::USAGE_MAX_LIST . ' entries';
        }
        foreach (is_array($node) ? $node : get_object_vars($node) as $k => $x) {
            if ($node instanceof \stdClass && !self::matches(Limits::EXTRA_KEY, (string) $k)) {
                return 'invalid key';
            }
            if (++$count > Limits::USAGE_MAX_VALUES) {
                return 'more than ' . Limits::USAGE_MAX_VALUES . ' values';
            }
            if ($x instanceof \stdClass || is_array($x)) {
                if ($depth + 1 > Limits::USAGE_MAX_DEPTH) {
                    return 'more than ' . Limits::USAGE_MAX_DEPTH . ' levels';
                }
                $err = self::usageError($x, $depth + 1, $count);
                if ($err !== null) {
                    return $err;
                }
            } elseif (is_float($x)) {
                if (!is_finite($x)) {
                    return 'invalid number';
                }
            } elseif (is_string($x)) {
                if (mb_strlen($x, 'UTF-8') > Limits::MAX_EXTRA_STRING || self::hasControl($x) || self::hasSpoofChar($x)) {
                    return 'invalid text';
                }
            }
        }
        return null;
    }

    /** @param array<mixed> $s */
    public static function session(array $s): ?string
    {
        $err = self::types($s, ['session_id' => 'string', 'cc_version' => 'string', 'account_id' => 'string']);
        if ($err !== null) {
            return $err;
        }
        if (!self::matches(Limits::ID_PATTERN, $s['session_id'] ?? '')) {
            return 'session_id invalid';
        }
        $version = $s['cc_version'] ?? '';
        if ($version !== '' && !self::matches(Limits::VERSION_PATTERN, $version)) {
            return 'cc_version invalid';
        }
        $accountId = $s['account_id'] ?? '';
        if ($accountId !== '' && !self::matches(Limits::ID_PATTERN, $accountId)) {
            return 'account_id invalid';
        }
        return null;
    }

    /** Checks an account. With "off" no address may come along. @param array<mixed> $a */
    public static function account(array $a): ?string
    {
        $err = self::types($a, ['account_id' => 'string', 'email_mode' => 'string', 'email' => 'string']);
        if ($err !== null) {
            return $err;
        }
        if (!self::matches(Limits::ID_PATTERN, $a['account_id'] ?? '')) {
            return 'account_id invalid';
        }
        $email = $a['email'] ?? '';
        switch ($a['email_mode'] ?? '') {
            case Limits::EMAIL_OFF:
                if ($email !== '') {
                    return 'address present although email_mode is off';
                }
                break;
            case Limits::EMAIL_SHORT:
            case Limits::EMAIL_FULL:
                // Length in bytes, like len() in Go.
                if ($email !== '' && (strlen($email) > Limits::MAX_EMAIL_LEN || !str_contains($email, '@')
                    || self::hasControl($email) || self::hasSpoofChar($email) || strpbrk($email, ' <>"') !== false)) {
                    return 'invalid address';
                }
                break;
            default:
                return 'email_mode invalid';
        }
        return null;
    }

    /** Checks the device data of a batch. @param array<mixed> $d */
    public static function device(array $d): ?string
    {
        $err = self::types($d, ['os' => 'string', 'arch' => 'string', 'tz' => 'string', 'plugin_version' => 'string'], 'device.');
        if ($err !== null) {
            return $err;
        }
        if (!in_array($d['os'] ?? '', ['windows', 'linux', 'darwin'], true)) {
            return 'device.os not allowed';
        }
        if (!in_array($d['arch'] ?? '', ['amd64', 'arm64'], true)) {
            return 'device.arch not allowed';
        }
        $tz = $d['tz'] ?? '';
        // "Local" would mean the time zone of the server instead of the device's.
        if ($tz === '' || strlen($tz) > Limits::MAX_TZ_LEN || $tz === 'Local') {
            return 'device.tz invalid';
        }
        if (!self::knownZone($tz)) {
            return 'device.tz unknown time zone';
        }
        if (!self::matches(Limits::VERSION_PATTERN, $d['plugin_version'] ?? '')) {
            return 'device.plugin_version invalid';
        }
        return null;
    }

    /** Checks a device name given by the user. */
    public static function deviceName(string $n): bool
    {
        if (!mb_check_encoding($n, 'UTF-8')) {
            return false;
        }
        $len = mb_strlen($n, 'UTF-8');
        if ($len < 1 || $len > Limits::MAX_DEVICE_NAME) {
            return false;
        }
        return !self::hasControl($n) && !self::hasSpoofChar($n);
    }

    /**
     * Checks a public signing key (sign_public_key, entries of sign_public_keys_previous): Base64 in the
     * standard alphabet with padding, exactly 44 characters, 32 bytes. Only the canonical form is valid (encoding it again
     * gives exactly the sent text), so a key has only one spelling.
     *
     * @return string|null the 32 bytes raw; null if invalid
     */
    public static function signKey(string $s): ?string
    {
        $raw = base64_decode($s, true);
        if ($raw === false || strlen($raw) !== Limits::SIGN_KEY_BYTES || base64_encode($raw) !== $s) {
            return null;
        }
        return $raw;
    }

    /**
     * true if the plugin version is older than $min (section "Minimum version" in protocol/doc.md): the three numbers
     * x.y.z at the start are compared, number by number; an addition after that does not count. A version that does not
     * start with x.y.z counts as too old. The numbers are compared as digit sequences so that long numbers do not
     * overflow.
     */
    public static function pluginOutdated(string $version, string $min = Limits::MIN_PLUGIN_VERSION): bool
    {
        $parts = static function (string $v): ?array {
            if (preg_match('/^([0-9]+)\.([0-9]+)\.([0-9]+)/', $v, $m) !== 1) {
                return null;
            }
            return array_map(static fn(string $n): string => ltrim($n, '0'), array_slice($m, 1));
        };
        $have = $parts($version);
        $want = $parts($min);
        if ($have === null || $want === null) {
            return true;
        }
        foreach ($have as $i => $n) {
            $cmp = strlen($n) <=> strlen($want[$i]) ?: strcmp($n, $want[$i]) <=> 0;
            if ($cmp !== 0) {
                return $cmp < 0;
            }
        }
        return false;
    }

    /** Checks the identifier of the computer when pairing (device_source): exactly 64 hex characters, lowercase. */
    public static function deviceSource(string $s): bool
    {
        return preg_match(Limits::DEVICE_SOURCE_PATTERN, $s) === 1;
    }

    /**
     * Checks complete_before of a history day: YYYY-MM-DD and a valid calendar date; the future is allowed
     * (it only counts up to today when saving). A missing field is not checked by the caller.
     */
    public static function legacyCompleteBefore(mixed $s): ?string
    {
        if (!self::matches(Limits::LEGACY_DATE_PATTERN, $s)) {
            return 'expected format YYYY-MM-DD';
        }
        if (!self::validDate((int) substr($s, 0, 4), (int) substr($s, 5, 2), (int) substr($s, 8, 2))) {
            return 'not a valid date';
        }
        return null;
    }

    /** Control characters (Unicode Cc), like unicode.IsControl. */
    private static function hasControl(string $s): bool
    {
        return preg_match('/[\p{Cc}]/u', $s) === 1;
    }

    /**
     * Format, line and paragraph separator and private use characters (e.g. U+202E, U+200B, U+2028) that could fake text
     * in the interface. hasControl only covers control characters.
     */
    private static function hasSpoofChar(string $s): bool
    {
        return preg_match('/[\p{Cf}\p{Zl}\p{Zp}\p{Co}]/u', $s) === 1;
    }

    /** Patterns only apply to text; non-text no longer reaches this point after the type check. */
    private static function matches(string $pattern, mixed $v): bool
    {
        return is_string($v) && preg_match($pattern, $v) === 1;
    }

    /**
     * Checks the field types like Go's decoder. A missing field and null count as a zero value and pass.
     * "object" is a JSON object (empty or with keys, not a list), "intmap" an object with integer values.
     *
     * @param array<mixed> $d
     * @param array<string, string> $spec
     */
    private static function types(array $d, array $spec, string $prefix = ''): ?string
    {
        foreach ($spec as $field => $type) {
            $v = $d[$field] ?? null;
            if ($v === null) {
                continue;
            }
            $ok = match ($type) {
                'string' => is_string($v),
                'int' => is_int($v),
                'bool' => is_bool($v),
                'object' => self::isObject($v),
                'intmap' => self::isIntMap($v),
                default => false,
            };
            if (!$ok) {
                return $prefix . $field . ': ' . self::TYPE_ERROR;
            }
        }
        return null;
    }

    /** Object whose values are all integers or null (null counts as 0, as in Go). */
    private static function isIntMap(mixed $v): bool
    {
        if (!self::isObject($v)) {
            return false;
        }
        foreach ($v as $n) {
            if ($n !== null && !is_int($n)) {
                return false;
            }
        }
        return true;
    }

    /** json_decode(..., true) turns {} and [] both into an empty array; lists that are not empty are no object. */
    private static function isObject(mixed $v): bool
    {
        return is_array($v) && ($v === [] || !array_is_list($v));
    }

    /**
     * Reads an RFC 3339 timestamp (like Go's time.Time) as [Unix seconds, nanoseconds].
     * Missing or null is the zero time (year 1), as in Go. Anything else that does not parse returns null.
     *
     * @return array{int, int}|null
     */
    private static function parseTimestamp(mixed $v): ?array
    {
        if ($v === null) {
            return [self::daysFromCivil(1, 1, 1) * 86400, 0];
        }
        if (!is_string($v) || preg_match(
            '/^([0-9]{4})-([0-9]{2})-([0-9]{2})T([0-9]{2}):([0-9]{2}):([0-9]{2})(?:\.([0-9]+))?(?:Z|([+-])([0-9]{2}):([0-9]{2}))\z/',
            $v,
            $m,
        ) !== 1) {
            return null;
        }
        [$y, $mo, $d, $h, $mi, $s] = [(int) $m[1], (int) $m[2], (int) $m[3], (int) $m[4], (int) $m[5], (int) $m[6]];
        if (!self::validDate($y, $mo, $d) || $h > 23 || $mi > 59 || $s > 59) {
            return null;
        }
        $offset = 0;
        if (isset($m[8]) && $m[8] !== '') {
            $oh = (int) $m[9];
            $om = (int) $m[10];
            if ($oh > 23 || $om > 59) {
                return null;
            }
            $offset = ($m[8] === '-' ? -1 : 1) * ($oh * 3600 + $om * 60);
        }
        $nanos = (int) substr(str_pad($m[7] ?? '', 9, '0'), 0, 9);
        return [self::daysFromCivil($y, $mo, $d) * 86400 + $h * 3600 + $mi * 60 + $s - $offset, $nanos];
    }

    /** True if the point in time $ts (seconds, nanoseconds) lies after $limitMs (milliseconds). @param array{int, int} $ts */
    private static function isAfter(array $ts, int $limitMs): bool
    {
        $sec = intdiv($limitMs, 1000);
        $ms = $limitMs % 1000;
        if ($ms < 0) {
            $ms += 1000;
            $sec--;
        }
        return $ts[0] > $sec || ($ts[0] === $sec && $ts[1] > $ms * 1_000_000);
    }

    /** Days from 2024-01-01 up to and including tomorrow (UTC); tomorrow because of time zones. */
    private static function checkLegacyDate(mixed $s, int $nowMs): ?string
    {
        if (!self::matches(Limits::LEGACY_DATE_PATTERN, $s)) {
            return 'date: expected format YYYY-MM-DD';
        }
        if (!self::validDate((int) substr($s, 0, 4), (int) substr($s, 5, 2), (int) substr($s, 8, 2))) {
            return 'date: not a valid date';
        }
        $sec = intdiv($nowMs, 1000);
        if ($nowMs % 1000 < 0) {
            $sec--;
        }
        $latest = gmdate('Y-m-d', $sec + 86400);
        // Both sides are YYYY-MM-DD; the text order is the time order.
        if ($s < Limits::EARLIEST_DATE || $s > $latest) {
            return 'date: outside the allowed period';
        }
        return null;
    }

    private static function validDate(int $y, int $m, int $d): bool
    {
        if ($m < 1 || $m > 12 || $d < 1) {
            return false;
        }
        $leap = $y % 4 === 0 && ($y % 100 !== 0 || $y % 400 === 0);
        $days = [31, $leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
        return $d <= $days[$m - 1];
    }

    /** Days since 1970-01-01 in the Gregorian calendar (algorithm by Howard Hinnant); gmmktime knows no year 1. */
    private static function daysFromCivil(int $y, int $m, int $d): int
    {
        if ($m <= 2) {
            $y--;
        }
        $era = intdiv($y >= 0 ? $y : $y - 399, 400);
        $yoe = $y - $era * 400;
        $doy = intdiv(153 * ($m + ($m > 2 ? -3 : 9)) + 2, 5) + $d - 1;
        $doe = $yoe * 365 + intdiv($yoe, 4) - intdiv($yoe, 100) + $doy;
        return $era * 146097 + $doe - 719468;
    }

    /**
     * Go loads time zones from its built-in database, case-sensitively and including old names
     * (US/Eastern, EST5EDT, Zulu). new DateTimeZone(), on the other hand, would also take "europe/berlin", "CEST" and "+02:00".
     * So only what PHP's list including old names contains exactly like this is valid.
     * The list comes from the time zone database of the running PHP version and may differ slightly from the list
     * built into Go (new or renamed zones).
     */
    private static function knownZone(string $tz): bool
    {
        self::$zones ??= \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC);
        return in_array($tz, self::$zones, true);
    }
}
