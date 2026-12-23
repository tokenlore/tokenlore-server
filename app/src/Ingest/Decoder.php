<?php

declare(strict_types=1);

namespace Tokenlore\Ingest;

use stdClass;
use Tokenlore\Protocol\Limits;
use Tokenlore\Protocol\Signature;
use Tokenlore\Protocol\Validator;

// Reads and checks delivery batches (protocol version 2, protocol/doc.md in the plugin repo) in the order of the
// "Server validation rules": minimum version (426), batch shape and limits, signature per line, content line (each 400 with
// path). Errors only name the field path and what is wrong with it, never the value.
//
// JSON is decoded with objects instead of associative arrays. Only that way do {} and [] stay distinguishable, and an
// object with the keys "0", "1" (e.g. tools named "0") is not taken for a list. Field names of the
// batch match, as with Go's encoding/json, even without regard to upper/lower case; the envelopes and the signed
// content lines, on the other hand, only with exactly the keys from the protocol.
final class Decoder
{
    /** Protocol version that every delivery carries. */
    public const VERSION = Limits::PROTOCOL_VERSION;

    public const TYPE_ERROR = Validator::TYPE_ERROR;

    // Accounts list: limit before decoding the elements.
    private const MAX_ACCOUNTS = 1000;

    // Maximum nesting depth; Go's decoder breaks off from 10,000 levels with a syntax error.
    private const MAX_DEPTH = 10_000;

    private const WS = " \t\n\r";

    // Fields of the structures with their type.
    private const DEVICE = ['os' => 'string', 'arch' => 'string', 'tz' => 'string', 'plugin_version' => 'string'];
    private const ACCOUNT = ['account_id' => 'string', 'email_mode' => 'string', 'email' => 'string'];
    private const SESSION = ['session_id' => 'string', 'cc_version' => 'string', 'account_id' => 'string'];

    // Lists in the order in which their elements are decoded; null stands for envelopes (z, s).
    private const LISTS = [
        'accounts' => self::ACCOUNT,
        'sessions' => self::SESSION,
        'requests' => null,
        'legacy_days' => null,
    ];

    // List limits in the order in which they are checked before the elements.
    private const LIST_LIMITS = [
        'requests' => Limits::MAX_REQUESTS_PER_BATCH,
        'legacy_days' => Limits::MAX_LEGACY_LIST,
        'accounts' => self::MAX_ACCOUNTS,
        'sessions' => Limits::MAX_SESSIONS_PER_BATCH,
    ];

    /**
     * Reads exactly one batch object. First the minimum version: if device.plugin_version is older than
     * Limits::MIN_PLUGIN_VERSION (or missing), PluginOutdated follows before any further check, so that even an
     * old plugin with a different batch shape gets the "update" message. After that, unknown fields, wrong
     * types and text after the object are errors; null counts as the zero value.
     * Result: v, device (os, arch, tz, plugin_version) and the lists accounts and sessions (each element with all
     * fields, "" if not there) as well as requests and legacy_days as envelopes ['z' => text, 's' => text or null].
     * The body limit is set by the caller.
     *
     * @return array<string, mixed>
     * @throws IngestError
     * @throws PluginOutdated
     */
    public static function decode(string $body): array
    {
        $end = self::firstValueEnd($body);
        if ($end === null) {
            throw new IngestError('', 'not valid JSON');
        }
        try {
            $top = json_decode(substr($body, 0, $end), false, self::MAX_DEPTH, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (\JsonException) {
            throw new IngestError('', 'not valid JSON');
        }
        if ($top === null) {
            throw new IngestError('', 'batch is not a JSON object');
        }
        if (!$top instanceof stdClass) {
            throw new IngestError('', self::TYPE_ERROR);
        }
        $version = self::pluginVersion($top);
        if ($version !== null && Validator::pluginOutdated($version)) {
            throw new PluginOutdated();
        }

        // First stage: lists stay undecoded, so that their length is checked before the elements. The pass notes
        // the first error in document order; a list error breaks off immediately.
        $batch = ['v' => 0, 'device' => self::zero(self::DEVICE)];
        $raw = [];
        $saved = null;
        foreach (get_object_vars($top) as $key => $value) {
            $name = strtolower((string) $key);
            if ($name === 'v') {
                if (is_int($value)) {
                    $batch['v'] = $value;
                } elseif ($value !== null) {
                    $saved ??= new IngestError('v', self::TYPE_ERROR);
                }
            } elseif ($name === 'device') {
                if ($value instanceof stdClass) {
                    $batch['device'] = self::struct($value, self::DEVICE, 'device', '', $saved, $batch['device']);
                } elseif ($value !== null) {
                    $saved ??= new IngestError('device', self::TYPE_ERROR);
                }
            } elseif (array_key_exists($name, self::LISTS)) {
                if ($value !== null && !is_array($value)) {
                    throw new IngestError($name, self::TYPE_ERROR);
                }
                $raw[$name] = $value ?? [];
            } else {
                // Never repeat the name from the input.
                $saved ??= new IngestError('', 'unknown field');
            }
        }
        unset($top);
        if ($saved !== null) {
            throw $saved;
        }
        // Only whitespace may follow after the object.
        if (strspn($body, self::WS, $end) !== strlen($body) - $end) {
            throw new IngestError('', 'text after the JSON object');
        }
        foreach (self::LIST_LIMITS as $name => $max) {
            if (count($raw[$name] ?? []) > $max) {
                throw new IngestError($name, "more than $max entries");
            }
        }

        // Second stage: each element strictly on its own.
        foreach (self::LISTS as $name => $spec) {
            $out = [];
            foreach ($raw[$name] ?? [] as $i => $el) {
                $path = $name . '[' . $i . ']';
                if ($spec === null) {
                    $out[] = self::envelope($el, $path);
                    continue;
                }
                $item = self::zero($spec);
                if ($el !== null) {
                    if (!$el instanceof stdClass) {
                        throw new IngestError($path, self::TYPE_ERROR);
                    }
                    $saved = null;
                    $item = self::struct($el, $spec, $path, $path, $saved, $item);
                    if ($saved !== null) {
                        throw $saved;
                    }
                }
                $out[] = $item;
            }
            unset($raw[$name]);
            $batch[$name] = $out;
        }
        return $batch;
    }

    /**
     * Checks a decoded batch and reads the signed lines. Order per "Server validation rules": first
     * batch shape and limits (version, device, accounts, sessions, envelopes), then the signature of each line against $signKeys,
     * then each content line. The first error breaks off.
     *
     * Result: the batch, in which requests holds the read requests and error lines (Validator::requestLine and
     * errorLine, told apart by kind) and legacy_days the read days (Validator::dayLine), each with z and s
     * as delivered.
     *
     * @param array<string, mixed> $b result of decode()
     * @param int $nowMs clock of the server in milliseconds
     * @param list<string> $signKeys signing keys of the delivering device (Devices::signKeys), 32 bytes raw
     * @return array<string, mixed>
     * @throws IngestError
     */
    public static function validate(array $b, int $nowMs, array $signKeys): array
    {
        if ($b['v'] !== self::VERSION) {
            throw new IngestError('v', 'protocol version not supported');
        }
        $err = Validator::device($b['device']);
        if ($err !== null) {
            throw self::fieldError('', $err, ['device.os', 'device.arch', 'device.tz', 'device.plugin_version']);
        }
        foreach ($b['accounts'] as $i => $a) {
            // "Address …" errors apply to the whole account; the address itself never comes into the message.
            $err = Validator::account($a);
            if ($err !== null) {
                throw self::fieldError("accounts[$i]", $err, ['account_id', 'email_mode']);
            }
        }
        foreach ($b['sessions'] as $i => $s) {
            $err = Validator::session($s);
            if ($err !== null) {
                throw self::fieldError("sessions[$i]", $err, ['session_id', 'cc_version', 'account_id']);
            }
        }
        foreach (['requests', 'legacy_days'] as $list) {
            foreach ($b[$list] as $i => $e) {
                if (strlen($e['z']) > Limits::MAX_LINE_BYTES) {
                    throw new IngestError("{$list}[$i].z", 'longer than ' . Limits::MAX_LINE_BYTES . ' bytes');
                }
                if (!mb_check_encoding($e['z'], 'UTF-8')) {
                    throw new IngestError("{$list}[$i].z", 'not valid UTF-8');
                }
            }
        }

        // Signature: the most recently matching key is tried first (usually the same one fits all lines).
        $order = $signKeys;
        foreach (['requests', 'legacy_days'] as $list) {
            foreach ($b[$list] as $i => $e) {
                $path = "{$list}[$i].s";
                if ($e['s'] === null) {
                    throw new IngestError($path, 'signature missing');
                }
                $sig = Signature::decode($e['s']);
                if ($sig === null) {
                    throw new IngestError($path, 'invalid signature');
                }
                $hit = Signature::matchingKey($e['z'], $sig, $order);
                if ($hit === null) {
                    throw new IngestError($path, 'signature matches none of the device\'s signing keys', 400, IngestError::REASON_SIGN_KEY_UNKNOWN);
                }
                if ($hit !== 0) {
                    $key = $order[$hit];
                    unset($order[$hit]);
                    array_unshift($order, $key);
                }
            }
        }

        foreach (['requests' => 'requestLine', 'legacy_days' => 'dayLine'] as $list => $check) {
            $rows = [];
            foreach ($b[$list] as $i => $e) {
                $path = "{$list}[$i].z";
                try {
                    $line = json_decode($e['z'], false, 64, JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    throw new IngestError($path, 'not valid JSON');
                }
                $err = self::lineForm($e['z']);
                if ($err !== null) {
                    throw new IngestError(self::join($path, $err[0]), $err[1]);
                }
                // requests holds requests and error lines; they are told apart by kind.
                $lineCheck = $list === 'requests' && $line instanceof stdClass && ($line->kind ?? null) === 'error' ? 'errorLine' : $check;
                $err = Validator::$lineCheck($line, $nowMs, $out);
                if ($err !== null) {
                    throw new IngestError(self::join($path, $err[0]), $err[1]);
                }
                $rows[] = $out + ['z' => $e['z'], 's' => $e['s']];
            }
            $b[$list] = $rows;
        }
        return $b;
    }

    /**
     * device.plugin_version, read without the other checks (name without regard to case, as
     * when decoding): "" if device or version are missing or null, null if a value has the wrong type
     * (the shape check reports that afterwards).
     */
    private static function pluginVersion(stdClass $top): ?string
    {
        $version = '';
        foreach (get_object_vars($top) as $key => $device) {
            if (strtolower((string) $key) !== 'device') {
                continue;
            }
            $version = '';
            if ($device === null) {
                continue;
            }
            if (!$device instanceof stdClass) {
                return null;
            }
            foreach (get_object_vars($device) as $field => $v) {
                if (strtolower((string) $field) !== 'plugin_version' || $v === null) {
                    continue;
                }
                if (!is_string($v)) {
                    return null;
                }
                $version = $v;
            }
        }
        return $version;
    }

    /**
     * Reads an envelope: an object with exactly the keys z (text, required) and s (text; if s is missing, the
     * signature check reports that with its path).
     *
     * @return array{z: string, s: string|null}
     */
    private static function envelope(mixed $el, string $path): array
    {
        if (!$el instanceof stdClass) {
            throw new IngestError($path, self::TYPE_ERROR);
        }
        $v = get_object_vars($el);
        foreach ($v as $k => $_) {
            if ($k !== 'z' && $k !== 's') {
                throw new IngestError($path, 'unknown field');
            }
        }
        if (!isset($v['z'])) {
            throw new IngestError("$path.z", 'missing');
        }
        if (!is_string($v['z'])) {
            throw new IngestError("$path.z", self::TYPE_ERROR);
        }
        $s = $v['s'] ?? null;
        if ($s !== null && !is_string($s)) {
            throw new IngestError("$path.s", self::TYPE_ERROR);
        }
        return ['z' => $v['z'], 's' => $s];
    }

    /**
     * Decodes an object into the text fields of $spec (like encoding/json into a structure). Unknown fields and
     * type errors are noted by $saved (only the first counts); null leaves the value unchanged.
     *
     * @param array<string, string> $spec field => 'string'
     * @param array<string, mixed> $into zero values or the state so far
     * @return array<string, mixed>
     */
    private static function struct(stdClass $o, array $spec, string $typePrefix, string $path, ?IngestError &$saved, array $into): array
    {
        foreach (get_object_vars($o) as $key => $v) {
            $field = strtolower((string) $key);
            if (!isset($spec[$field])) {
                $saved ??= new IngestError($path, 'unknown field');
                continue;
            }
            if ($v === null) {
                continue;
            }
            if (!is_string($v)) {
                $saved ??= new IngestError($typePrefix . '.' . $field, self::TYPE_ERROR);
                continue;
            }
            $into[$field] = $v;
        }
        return $into;
    }

    /** @param array<string, string> $spec @return array<string, string> */
    private static function zero(array $spec): array
    {
        return array_fill_keys(array_keys($spec), '');
    }

    /**
     * Translates a message of the validator into an exact path (fieldError in validate.go): if one of the
     * named fields stands in front, it becomes part of the path and is removed from the message. For type errors ("<field>: wrong type …")
     * the field is always split off; they only occur if the decoder let something through.
     *
     * @param list<string> $fields
     */
    private static function fieldError(string $p, string $msg, array $fields): IngestError
    {
        $suffix = ': ' . self::TYPE_ERROR;
        if (str_ends_with($msg, $suffix)) {
            return new IngestError(self::join($p, substr($msg, 0, -strlen($suffix))), self::TYPE_ERROR);
        }
        foreach ($fields as $f) {
            if (!str_starts_with($msg, $f)) {
                continue;
            }
            $rest = substr($msg, strlen($f));
            if (str_starts_with($rest, ': ')) {
                return new IngestError(self::join($p, $f), substr($rest, 2));
            }
            if (str_starts_with($rest, ' ')) {
                return new IngestError(self::join($p, $f), substr($rest, 1));
            }
        }
        return new IngestError($p, $msg);
    }

    private static function join(string $p, string $f): string
    {
        return $p === '' || $f === '' ? $p . $f : $p . '.' . $f;
    }

    /**
     * Shape of a content line that json_decode does not see: compact (no whitespace outside of texts, that is how the
     * plugin writes z with MarshalLine) and no key duplicated in an object, on every level. json_decode would quietly
     * take the last value for duplicate keys; another reader of z would then see different values than the columns.
     * Expects valid JSON (after json_decode). Result: null or [path in z, message]; the path names the object,
     * a key only if it satisfies Limits::EXTRA_KEY (otherwise it ends at the object before it), never the duplicated one.
     *
     * @return array{0:string, 1:string}|null
     */
    private static function lineForm(string $z): ?array
    {
        $n = strlen($z);
        for ($i = 0; $i < $n;) {
            $j = $i + strcspn($z, '"' . self::WS, $i);
            if ($j >= $n) {
                break;
            }
            if ($z[$j] !== '"') {
                return ['', 'not compact (whitespace outside strings)'];
            }
            $i = self::stringEnd($z, $j) ?? $n;
        }
        $i = 0;
        return self::uniqueKeys($z, $i, '');
    }

    /**
     * Checks the value from position $i (compact, valid JSON) for duplicate keys and sets $i behind it.
     *
     * @return array{0:string, 1:string}|null
     */
    private static function uniqueKeys(string $z, int &$i, string $path): ?array
    {
        $c = $z[$i];
        if ($c === '"') {
            $i = (int) self::stringEnd($z, $i);
            return null;
        }
        if ($c !== '{' && $c !== '[') {
            $i += strcspn($z, ',]}', $i);
            return null;
        }
        $i++;
        $close = $c === '{' ? '}' : ']';
        if ($z[$i] === $close) {
            $i++;
            return null;
        }
        $seen = [];
        for ($n = 0;; $n++) {
            $sub = $path . '[' . $n . ']';
            if ($c === '{') {
                $end = (int) self::stringEnd($z, $i);
                $key = (string) json_decode(substr($z, $i, $end - $i));
                if (isset($seen[$key])) {
                    return [$path, 'duplicate key'];
                }
                $seen[$key] = true;
                $i = $end + 1; // behind the colon
                $sub = preg_match(Limits::EXTRA_KEY, $key) === 1 ? self::join($path, $key) : $path;
            }
            $err = self::uniqueKeys($z, $i, $sub);
            if ($err !== null) {
                return $err;
            }
            if ($z[$i++] === $close) {
                return null;
            }
        }
    }

    /**
     * End (byte position after it) of the first JSON value after leading whitespace, without checking it; null if
     * there is none or it does not end. That way text after the object can be told apart from broken JSON,
     * like with Go's json.Decoder, which reads exactly one value.
     */
    private static function firstValueEnd(string $s): ?int
    {
        $n = strlen($s);
        $i = strspn($s, self::WS);
        if ($i >= $n) {
            return null;
        }
        $c = $s[$i];
        if ($c === '"') {
            return self::stringEnd($s, $i);
        }
        if ($c !== '{' && $c !== '[') {
            // Number or literal: up to the next whitespace or structural character.
            return $i + max(1, strcspn($s, self::WS . '{}[],:"', $i));
        }
        $depth = 0;
        while (true) {
            $i += strcspn($s, '{}[]"', $i);
            if ($i >= $n) {
                return null;
            }
            $c = $s[$i];
            if ($c === '"') {
                $i = self::stringEnd($s, $i);
                if ($i === null) {
                    return null;
                }
                continue;
            }
            if ($c === '{' || $c === '[') {
                $depth++;
            } elseif (--$depth === 0) {
                return $i + 1;
            }
            $i++;
        }
    }

    /** Position after the closing quote of the text that starts at $i; null if it does not end. */
    private static function stringEnd(string $s, int $i): ?int
    {
        $n = strlen($s);
        $i++;
        while (true) {
            $i += strcspn($s, '"\\', $i);
            if ($i >= $n) {
                return null;
            }
            if ($s[$i] === '"') {
                return $i + 1;
            }
            $i += 2;
        }
    }
}
