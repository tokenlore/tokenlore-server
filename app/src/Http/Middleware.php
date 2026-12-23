<?php

declare(strict_types=1);

namespace Tokenlore\Http;

use Closure;
use Tokenlore\RateLimit\IpKey;
use Tokenlore\RateLimit\Limits;
use Tokenlore\Util\MediaType;

// Middleware as in the Go server (internal/httpapi/middleware.go and ratelimit.go).
// Each method returns a layer: Closure(callable $next): Closure(Request, array $params): Response.
// You compose layers with Middleware::chain() around a handler; the first layer runs first.
final class Middleware
{
    private readonly Closure $clock;
    private readonly ?Closure $duty;

    /**
     * @param (callable(): int)|null $clock Unix seconds (default: time())
     * @param bool $trustProxy evaluate X-Forwarded-For (server setting "Behind a proxy")
     * @param (callable(int): ?string)|null $duty the duty that currently applies to the account (Email\Duty::of: code or
     *        null); null: no duty (tests without mail sending)
     */
    public function __construct(
        private readonly SessionResolver $sessions,
        private readonly RateLimiter $limiter,
        ?callable $clock = null,
        private readonly bool $trustProxy = false,
        ?callable $duty = null,
    ) {
        $this->clock = $clock === null ? time(...) : Closure::fromCallable($clock);
        $this->duty = $duty === null ? null : Closure::fromCallable($duty);
    }

    /** Composes the layers around the handler; $layers[0] is the outermost. */
    public static function chain(callable $handler, callable ...$layers): callable
    {
        foreach (array_reverse($layers) as $layer) {
            $handler = $layer($handler);
        }
        return $handler;
    }

    /**
     * Rejects requests without content type application/json (parameters like charset are allowed): 415. Strict like
     * mime.ParseMediaType in the Go server: even a broken parameter ("application/json; charset") yields 415.
     */
    public function jsonOnly(): Closure
    {
        return static fn(callable $next): Closure => static function (Request $r, array $p) use ($next): Response {
            if (MediaType::parse($r->header('content-type') ?? '') !== 'application/json') {
                return ErrorCode::response(415, 'unsupported_media_type');
            }
            return $next($r, $p);
        };
    }

    /** Limits the body to $bytes bytes: 413. */
    public function maxBody(int $bytes): Closure
    {
        return static fn(callable $next): Closure => static function (Request $r, array $p) use ($next, $bytes): Response {
            if (strlen($r->body) > $bytes) {
                return ErrorCode::response(413, 'request_too_large');
            }
            return $next($r, $p);
        };
    }

    /**
     * Limits per client IP (IPv6 per /64, additionally aggregated per /48); runs before every expensive work.
     * $bucket: a name from Limits::PER_IP (login, pair, recovery, link, forgot, ca, info, session, ingest_ip). On rejection 429
     * with Retry-After.
     */
    public function limitIp(string $bucket): Closure
    {
        if (!isset(Limits::PER_IP[$bucket])) {
            throw new \InvalidArgumentException('Unknown rate limit: ' . $bucket);
        }
        return fn(callable $next): Closure => function (Request $r, array $p) use ($next, $bucket): Response {
            return $this->ipAllowed($r, $bucket) ? $next($this->withIp($r), $p) : $this->tooMany($bucket);
        };
    }

    /**
     * Checks the session cookie (SessionCookie; if it is missing or occurs twice: 401; format first, without
     * database) and stores uid, csrf, role and team_view (bool) as request attributes. As in the Go server, the
     * session limit per IP stands in front: 429 or 401.
     *
     * Then the duty (Email\Duty): if one applies to the account that is not in $allowed, 403 with its code. Every
     * endpoint with a session is thus blocked as long as it does not expressly allow the duty.
     */
    public function requireSession(string ...$allowed): Closure
    {
        return fn(callable $next): Closure => function (Request $r, array $p) use ($next, $allowed): Response {
            if (!$this->ipAllowed($r, 'session')) {
                return $this->tooMany('session');
            }
            $token = SessionCookie::token($r);
            if ($token === null || !self::validSessionToken($token)) {
                return ErrorCode::response(401, 'not_logged_in');
            }
            $user = $this->sessions->user($token, ($this->clock)());
            if ($user === null) {
                return ErrorCode::response(401, 'not_logged_in');
            }
            $duty = $this->duty === null ? null : ($this->duty)($user['uid']);
            if ($duty !== null && !in_array($duty, $allowed, true)) {
                return ErrorCode::response(403, $duty);
            }
            return $next($this->withIp($r)->withAttr('uid', $user['uid'])->withAttr('csrf', $user['csrf'])->withAttr('role', $user['role'])
                ->withAttr('team_view', ($user['team_view'] ?? false) === true), $p);
        };
    }

    /** Stores the client IP as the attribute ip (for the security log; proxy rule as for the rate limit). */
    private function withIp(Request $r): Request
    {
        return $r->withAttr('ip', $r->clientIp($this->trustProxy));
    }

    /** Requires the matching X-CSRF-Token for methods that change something: 403. To be used after requireSession. */
    public function requireCsrf(): Closure
    {
        return static fn(callable $next): Closure => static function (Request $r, array $p) use ($next): Response {
            if (in_array($r->method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                $want = (string) $r->attr('csrf', '');
                if ($want === '' || !hash_equals($want, $r->header('x-csrf-token') ?? '')) {
                    return ErrorCode::response(403, 'csrf_failed');
                }
            }
            return $next($r, $p);
        };
    }

    /** Only for admins: 403. To be used after requireSession. */
    public function requireAdmin(): Closure
    {
        return static fn(callable $next): Closure => static function (Request $r, array $p) use ($next): Response {
            if ($r->attr('role') !== 'admin') {
                return ErrorCode::response(403, 'forbidden');
            }
            return $next($r, $p);
        };
    }

    /**
     * Only for the admin and for members with the "Team overview" switch on (Team\TeamView): 403. To be used after
     * requireSession; like the role, the session check reads the switch fresh on every request, so once it is switched off,
     * the very next request is rejected.
     */
    public function requireTeamView(): Closure
    {
        return static fn(callable $next): Closure => static function (Request $r, array $p) use ($next): Response {
            if ($r->attr('role') !== 'admin' && $r->attr('team_view') !== true) {
                return ErrorCode::response(403, 'forbidden');
            }
            return $next($r, $p);
        };
    }

    /** Checks the format (base64url, 32 bytes = 43 characters) before the database is asked. */
    public static function validSessionToken(string $v): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{43}\z/', $v) === 1;
    }

    // Limit per IP (IPv6 per /64), then for IPv6 the aggregate limit per /48 with Limits::AGGREGATE_FACTOR-
    // fold rate and burst (like ipLimiter.allow in the Go server). IpKey does the shortening of the address.
    //
    // Deviation from the Go server: the aggregate limit is looked at beforehand without consuming. If it is exhausted,
    // the request is rejected without creating a bucket for the /64 or charging it; otherwise an attacker with changing
    // /64s from one /48 would fill the table. Afterwards it consumes, as in Go, first the /64, then the /48.
    private function ipAllowed(Request $r, string $bucket): bool
    {
        [$perSecond, $burst] = Limits::PER_IP[$bucket];
        $ip = $r->clientIp($this->trustProxy);
        $aggregate = IpKey::aggregate($ip);
        $aggKey = 'ip48:' . $bucket . ':' . $aggregate;
        $aggPerSecond = $perSecond * Limits::AGGREGATE_FACTOR;
        $aggBurst = $burst * Limits::AGGREGATE_FACTOR;
        if ($aggregate !== null && !$this->limiter->peek($aggKey, $aggPerSecond, $aggBurst)) {
            return false;
        }
        if (!$this->limiter->allow('ip:' . $bucket . ':' . IpKey::perIp($ip), $perSecond, $burst)) {
            return false;
        }
        return $aggregate === null || $this->limiter->allow($aggKey, $aggPerSecond, $aggBurst);
    }

    private function tooMany(string $bucket): Response
    {
        $retry = Limits::retryAfter(Limits::PER_IP[$bucket][0]);
        return ErrorCode::response(429, 'too_many_requests')->withHeader('Retry-After', (string) $retry);
    }
}
