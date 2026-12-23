<?php

declare(strict_types=1);

namespace Tokenlore\Protocol;

// Limits and patterns of the delivery format, taken from https://github.com/tokenlore/tokenlore/blob/main/protocol/limits.go and validate.go.
// The Go name MaxBatchBytes is MAX_BATCH_BYTES here. Patterns end with \z, because $ in PCRE also matches before a
// trailing line break, which the Go pattern does not.
final class Limits
{
    // Limits of a delivery batch (limits.go).
    public const MAX_BATCH_BYTES = 1 << 20;
    public const MAX_REQUESTS_PER_BATCH = 2000;
    public const MAX_EXTRA_FIELDS = 16;
    public const MAX_EXTRA_STRING = 64;
    public const MAX_EMAIL_LEN = 254;
    public const MAX_SESSIONS_PER_BATCH = 10_000;
    public const MAX_DEVICE_NAME = 64;
    public const MAX_TZ_LEN = 64;
    /** Maximum number of history days (legacy_days) per batch. */
    public const MAX_LEGACY_LIST = 10_000;
    public const MAX_LEGACY_NUMBER = 1_000_000_000_000;
    /** Maximum number of models per history day. */
    public const MAX_LEGACY_MODELS = 64;

    /** Protocol version of each delivery batch (field v). */
    public const PROTOCOL_VERSION = 2;

    // Signed line (section "Envelope" and "Content line" in protocol/doc.md).
    /** Maximum length of the content line z in bytes (UTF-8, decoded value). */
    public const MAX_LINE_BYTES = 8192;
    /** utc_offset_min: at most ±14 h in minutes. */
    public const MAX_UTC_OFFSET_MIN = 840;
    /** usage: at most this many levels (usage itself is level 1), values in total and entries per list. */
    public const USAGE_MAX_DEPTH = 4;
    public const USAGE_MAX_VALUES = 256;
    public const USAGE_MAX_LIST = 64;

    /** Clock skew a timestamp may have in the future (Go: MaxFutureSkew, 5 minutes), in milliseconds. */
    public const MAX_FUTURE_SKEW_MS = 5 * 60 * 1000;

    /** Oldest plugin version the server accepts (x.y.z); GET /api/plugin/info names it. */
    public const MIN_PLUGIN_VERSION = '0.6.0';

    /** Public Ed25519 signing key when pairing: 32 bytes, as Base64 with padding exactly 44 characters. */
    public const SIGN_KEY_BYTES = 32;
    /** Maximum number of previous signing keys (sign_public_keys_previous) per pairing. */
    public const MAX_SIGN_KEYS_PREVIOUS = 16;
    /**
     * Maximum number of different signing keys per device (current and previous together). Ingest checks each
     * line against all keys of the device; without a limit, the computation time of a delivery would grow with every
     * pairing. A plugin reports at most 1 + 16 keys. The last reported current key always stays; beyond that the
     * oldest ones drop off, also after merging (Devices::capSignKeys). 2000 lines then cost in the worst case about
     * 32 instead of one check per line (measured a good 2 s instead of 0.1 s).
     */
    public const MAX_SIGN_KEYS_PER_DEVICE = 32;

    public const MODEL_PATTERN ='/^[A-Za-z0-9._-]{1,64}\z/';

    /** Device key: tl_dk_ + 32 bytes base64url without padding. */
    public const DEVICE_KEY_PATTERN = '/^tl_dk_[A-Za-z0-9_-]{43}\z/';

    /** Identifier of the computer when pairing (device_source): hex HMAC-SHA256, exactly 64 characters, lowercase. */
    public const DEVICE_SOURCE_PATTERN = '/^[0-9a-f]{64}\z/';

    // Field limits (validate.go).
    public const MAX_ID_LEN = 128;
    public const MAX_SHORT_TEXT = 32;
    public const MAX_TOOLS = 64;
    public const MAX_TOKENS_PER_FIELD = 100_000_000;
    public const MAX_COUNT_PER_FIELD = 10_000;
    /** tool_input_stream_ms and thinking_duration_ms of a request: at most one day. */
    public const MAX_DURATION_MS = 86_400_000;
    /** api_error_status of an error line (HTTP status). */
    public const MIN_API_ERROR_STATUS = 100;
    public const MAX_API_ERROR_STATUS = 599;
    /** resets_at of an error line in Unix seconds. */
    public const MAX_RESETS_AT = 100_000_000_000;

    public const ID_PATTERN = '/^[A-Za-z0-9._:-]{1,128}\z/';
    public const TOOL_PATTERN = '/^[A-Za-z0-9._:-]{1,128}\z/';
    /**
     * stop_reason, effort, entrypoint, prompt_cache_requested and cache_miss_reason; in error lines error,
     * rate_limit_type, limit_status and overage_status.
     */
    public const STOP_PATTERN = '/^[A-Za-z0-9_.-]{1,32}\z/';
    /** attribution_plugin and attribution_agent, such as "codecycle:builder". */
    public const ATTRIBUTION_PATTERN = '/^[A-Za-z0-9._:-]{1,64}\z/';
    public const VERSION_PATTERN = '/^[0-9A-Za-z.+-]{1,32}\z/';
    public const EXTRA_KEY = '/^[A-Za-z0-9_]{1,64}\z/';
    public const LEGACY_DATE_PATTERN = '/^[0-9]{4}-[0-9]{2}-[0-9]{2}\z/';
    /** ts of a content line: always UTC with Z, fractions at most 9 digits. */
    public const TS_PATTERN = '/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(\.[0-9]{1,9})?Z\z/';

    /** Earliest allowed timestamp (Go: Earliest, 2024-01-01T00:00:00Z) as Unix seconds and as a date. */
    public const EARLIEST_UNIX = 1704067200;
    public const EARLIEST_DATE = '2024-01-01';

    // Values for email_mode (protocol.go).
    public const EMAIL_OFF = 'off';
    public const EMAIL_SHORT = 'short';
    public const EMAIL_FULL = 'full';
}
