<?php

declare(strict_types=1);

namespace Tokenlore\RateLimit;

// The limits of the routes, values like ratelimit.Config.WithDefaults in the Go server.
// *_PER_* is the rate in requests per second, *_BURST the amount that goes through at once.
// MaxLogins/LoginWait of the Go server (concurrent password checks) are not rate limits
// and are not listed here.
final class Limits
{
    // Ingest: per device and per IP (the IP limit applies before authentication).
    public const INGEST_PER_KEY = 10.0;
    public const INGEST_PER_KEY_BURST = 20;
    public const INGEST_PER_IP = 20.0;
    public const INGEST_PER_IP_BURST = 40;

    // Login and Pair: per IP 1 attempt every 6 s (10 per minute), burst 5.
    public const LOGIN_PER_IP = 1.0 / 6.0;
    public const LOGIN_BURST = 5;
    public const PAIR_PER_IP = 1.0 / 6.0;
    public const PAIR_BURST = 5;

    // Emergency access (start and finish): like Login, but its own bucket, so recovery spam does not
    // block the login, and the other way round.
    public const RECOVERY_PER_IP = 1.0 / 6.0;
    public const RECOVERY_BURST = 5;

    // Invitation links (check and redeem, without login): like Login, but its own bucket.
    public const LINK_PER_IP = 1.0 / 6.0;
    public const LINK_BURST = 5;

    // "Forgot your password?" (request and redeem the code, without login): like Login, but its own bucket. Plus the limits
    // per account and for the server (RESET_CODE_*, CODE_MAILS_PER_HOUR) and Codes::MAX_FAILURES per code.
    public const FORGOT_PER_IP = 1.0 / 6.0;
    public const FORGOT_BURST = 5;

    // Fetch of the public CA certificate (without login): per IP 1 every 2 s (30 per minute), burst 10.
    public const CA_PER_IP = 0.5;
    public const CA_BURST = 10;

    // Fetch of the server identifier before pairing (without login): like the CA fetch, but its own bucket.
    public const INFO_PER_IP = 0.5;
    public const INFO_BURST = 10;

    // All session routes per IP, before the session check.
    public const SESSION_PER_IP = 20.0;
    public const SESSION_BURST = 60;

    // Code mails (Email\CodeQuota), in seconds and count; only successful sends are counted, so nobody
    // locks itself out with wrong mail settings. Codes for confirming an address and for the password reset
    // ("Forgot your password?", "Send a new code"): per account and purpose 1 per minute, 5 per day; a new code
    // replaces the old one. For the whole server at most 20 code mails per hour, all kinds together.
    public const CONFIRM_CODE_INTERVAL = 60;
    public const CONFIRM_CODES_PER_DAY = 5;
    public const RESET_CODE_INTERVAL = 60;
    public const RESET_CODES_PER_DAY = 5;
    public const CODE_MAILS_PER_HOUR = 20;

    // Rate and burst of the IPv6 /48 aggregate limit compared to the limit per /64 (ratelimit.AggregateFactor).
    public const AGGREGATE_FACTOR = 16;

    // Limits per client IP for Http\Middleware::limitIp: name => [rate per second, burst].
    public const PER_IP = [
        'login' => [self::LOGIN_PER_IP, self::LOGIN_BURST],
        'pair' => [self::PAIR_PER_IP, self::PAIR_BURST],
        'recovery' => [self::RECOVERY_PER_IP, self::RECOVERY_BURST],
        'link' => [self::LINK_PER_IP, self::LINK_BURST],
        'forgot' => [self::FORGOT_PER_IP, self::FORGOT_BURST],
        'ca' => [self::CA_PER_IP, self::CA_BURST],
        'info' => [self::INFO_PER_IP, self::INFO_BURST],
        'session' => [self::SESSION_PER_IP, self::SESSION_BURST],
        'ingest_ip' => [self::INGEST_PER_IP, self::INGEST_PER_IP_BURST],
    ];

    // Rounding leeway: 1 / (1/6) comes out just above 6 in floating point.
    private const EPSILON = 1e-9;

    private function __construct()
    {
    }

    /**
     * Wait time until the next token in whole seconds, at least 1, for the Retry-After header
     * of the 429 response (like RetryAfter in the Go server: from the rate, not from the fill level).
     */
    public static function retryAfter(float $perSecond): int
    {
        if (!is_finite($perSecond) || $perSecond <= 0) {
            return 1;
        }
        return max(1, (int) ceil(1.0 / $perSecond - self::EPSILON));
    }
}
