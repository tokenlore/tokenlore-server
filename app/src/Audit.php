<?php

declare(strict_types=1);

namespace Tokenlore;

use Closure;
use LogicException;
use Tokenlore\Http\Request;

// Security events to the log (like internal/audit on the Go server): one line per event
// "security {JSON}" with event name, user ID (0: unknown), IP and object IDs. Never passwords,
// codes, keys, tokens, names or raw input; fields with a telling name are rejected.
final class Audit
{
    private const SECRET_FIELD = '/pass|pw|code|key|token|secret|csrf/i';

    private readonly Closure $log;

    /** @param (callable(string): void)|null $log destination of the lines (default: error_log) */
    public function __construct(?callable $log = null)
    {
        $this->log = $log === null ? static function (string $line): void {
            error_log($line);
        } : Closure::fromCallable($log);
    }

    /** @param array<string,int|string> $fields object IDs, counts, ways (via) – nothing secret */
    public function event(string $name, ?int $uid, array $fields = []): void
    {
        foreach (array_keys($fields) as $key) {
            if (preg_match(self::SECRET_FIELD, (string) $key) === 1) {
                throw new LogicException('Field not allowed in the security log: ' . $key);
            }
        }
        // JSON escapes line breaks: one event stays one line.
        ($this->log)('security ' . json_encode(['event' => $name, 'user' => $uid ?? 0] + $fields,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    }

    /**
     * Event of an HTTP request with client IP. The middleware sets the IP (limitIp, requireSession; with
     * the same proxy rule as the rate limit), otherwise REMOTE_ADDR applies.
     *
     * @param array<string,int|string> $fields
     */
    public function request(Request $r, string $name, ?int $uid, array $fields = []): void
    {
        $this->event($name, $uid, ['ip' => (string) $r->attr('ip', $r->clientIp(false))] + $fields);
    }
}
