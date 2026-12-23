<?php

declare(strict_types=1);

namespace Tokenlore\RateLimit;

use Closure;
use Tokenlore\Db\Database;
use Tokenlore\Http\RateLimiter;

// Token bucket per key in the rate_limits table (bucket, tokens, updated_ms), so the
// limits hold across PHP requests. The caller passes rate and burst with each request
// (see Limits for the values); the table only holds the fill level. The limits per client IP (with the
// IPv6 shortening from IpKey) are put on top of that by Http\Middleware::limitIp.
final class Limiter implements RateLimiter
{
    // Unused entries are removed after this long (ratelimit.IdleTTL).
    public const IDLE_TTL_MS = 600_000;

    // allow() cleans up on average on every SWEEP_ONE_IN-th call (1 %).
    private const SWEEP_ONE_IN = 100;

    // Maximum number of entries (ratelimit.MaxEntries); sweep() deletes the oldest beyond that.
    public const MAX_ENTRIES = 100_000;

    // Longer keys end up in the table only as a hash (otherwise arbitrarily long keys would bloat it).
    private const MAX_KEY_LENGTH = 64;

    // Rounding leeway: 6000 ms at 1/6 per s come out just under 1 token in floating point.
    private const EPSILON = 1e-9;

    // Fill level of an existing bucket at the point in time :now, at most :burst.
    private const REFILLED = 'min(:burst, tokens + max(0, :now - updated_ms) * cast(:per_ms as real))';

    // The bucket is full again at the point in time :now (with the stored rate); deleting then changes nothing.
    // Overflow buckets are exempt: they are never displaced.
    private const FULL = "(tokens + max(0, :now - updated_ms) * per_ms >= burst - " . self::EPSILON
        . " and bucket not like '" . self::OVERFLOW_PREFIX . "%')";

    // Prefix of the overflow buckets per route (see allow()).
    private const OVERFLOW_PREFIX = 'overflow:';

    private readonly Closure $nowMs;

    /**
     * @param callable():int $nowMs clock in milliseconds (controllable in tests)
     * @param int $maxEntries maximum number of entries (small in tests)
     */
    public function __construct(
        private readonly Database $db,
        callable $nowMs,
        private readonly int $maxEntries = self::MAX_ENTRIES,
    ) {
        $this->nowMs = Closure::fromCallable($nowMs);
    }

    /**
     * Uses a token of the bucket if one is there. The bucket fills with $perSecond per
     * second up to at most $burst; a new bucket starts full. A rejected request writes
     * nothing, so it does not push back the refills. Rate and burst are in the row as well, so that
     * sweep() can tell which buckets are full again.
     *
     * If the table is full (maxEntries) and no full bucket can be displaced, new
     * keys do not get a row of their own, but share the overflow bucket of their route. Exhausted
     * buckets are never deleted: otherwise an attacker could displace their own with a flood of new
     * keys.
     */
    public function allow(string $bucket, float $perSecond, int $burst): bool
    {
        if ($burst < 1) {
            return false;
        }
        if (is_infinite($perSecond) && $perSecond > 0) {
            return true;
        }
        if (random_int(1, self::SWEEP_ONE_IN) === 1) {
            $this->sweep();
        }

        // Existing bucket: refill and use, if a token is there.
        $pdo = $this->db->pdo();
        $st = $pdo->prepare(
            'update rate_limits set tokens = max(0.0, ' . self::REFILLED . ' - 1), updated_ms = :now,'
            . ' per_ms = :per_ms, burst = :burst'
            . ' where bucket = :bucket and ' . self::REFILLED . ' >= 1 - ' . self::EPSILON,
        );
        $this->bind($st, $bucket, $perSecond, $burst);
        $st->execute();
        if ($st->rowCount() === 1) {
            return true;
        }
        $st = $pdo->prepare('select 1 from rate_limits where bucket = ?');
        $st->execute([self::storageKey($bucket)]);
        if ($st->fetchColumn() !== false) {
            return false; // present, but empty
        }

        // New bucket: count, displace and create under the write lock, so the maximum also
        // holds with concurrent requests. If a transaction is already running, its lock applies.
        $create = function () use ($bucket, $perSecond, $burst): bool {
            $excess = $this->count() - $this->maxEntries + 1;
            if ($excess > 0 && $this->evictFull($excess) < $excess) {
                // No room: all new keys of the route share the overflow bucket with
                // AGGREGATE_FACTOR times the rate and burst. It is never displaced; your own (maybe
                // exhausted) bucket cannot be reset that way, and not everyone is locked out.
                return $this->upsert(
                    self::OVERFLOW_PREFIX . self::route($bucket),
                    $perSecond * Limits::AGGREGATE_FACTOR,
                    $burst * Limits::AGGREGATE_FACTOR,
                );
            }
            return $this->upsert($bucket, $perSecond, $burst);
        };
        return $this->db->inTransaction() ? $create() : (bool) $this->db->tx($create);
    }

    // Creates the bucket (full, one token used) or uses one as above, if it already exists.
    private function upsert(string $bucket, float $perSecond, int $burst): bool
    {
        $st = $this->db->pdo()->prepare(
            'insert into rate_limits (bucket, tokens, updated_ms, per_ms, burst)'
            . ' values (:bucket, :burst - 1, :now, :per_ms, :burst)'
            . ' on conflict (bucket) do update set'
            . ' tokens = max(0.0, ' . self::REFILLED . ' - 1), updated_ms = :now, per_ms = :per_ms, burst = :burst'
            . ' where ' . self::REFILLED . ' >= 1 - ' . self::EPSILON,
        );
        $this->bind($st, $bucket, $perSecond, $burst);
        $st->execute();
        return $st->rowCount() === 1;
    }

    // Route of a key for the overflow: keys have the form <kind>:<route>:<subject>
    // (e.g. "ip:login:192.0.2.7", the subject may contain colons) or <route>:<subject>
    // (e.g. "ingest-key:7"); without a colon the route is empty. This keeps the number of
    // overflow buckets small.
    private static function route(string $bucket): string
    {
        $parts = explode(':', $bucket, 3);
        return match (count($parts)) {
            1 => '',
            2 => $parts[0],
            default => $parts[0] . ':' . $parts[1],
        };
    }

    /**
     * Like allow(), but without using a token and without writing: true if the bucket currently has a
     * token. An unknown bucket counts as full.
     */
    public function peek(string $bucket, float $perSecond, int $burst): bool
    {
        if ($burst < 1) {
            return false;
        }
        if (is_infinite($perSecond) && $perSecond > 0) {
            return true;
        }
        $st = $this->db->pdo()->prepare('select ' . self::REFILLED . ' from rate_limits where bucket = :bucket');
        $this->bind($st, $bucket, $perSecond, $burst);
        $st->execute();
        $tokens = $st->fetchColumn();
        return $tokens === false || (float) $tokens >= 1 - self::EPSILON;
    }

    private function bind(\PDOStatement $st, string $bucket, float $perSecond, int $burst): void
    {
        $st->bindValue(':bucket', self::storageKey($bucket));
        $st->bindValue(':burst', $burst, \PDO::PARAM_INT);
        $st->bindValue(':now', ($this->nowMs)(), \PDO::PARAM_INT);
        $st->bindValue(':per_ms', max(0.0, $perSecond) / 1000.0);
    }

    // Key as it is stored in the table: up to MAX_KEY_LENGTH characters unchanged, longer as
    // "sha256:<hex>". A short key can thus never look like a hash (that one is 71 characters long).
    private static function storageKey(string $bucket): string
    {
        return strlen($bucket) > self::MAX_KEY_LENGTH ? 'sha256:' . hash('sha256', $bucket) : $bucket;
    }

    /**
     * Wait time for Retry-After, see Limits::retryAfter. $bucket is unused and only there
     * because of the signature.
     */
    public function retryAfter(string $bucket, float $perSecond): int
    {
        return Limits::retryAfter($perSecond);
    }

    // Deletes entries that have not been written to for IDLE_TTL_MS and are full again; a
    // new entry then changes nothing. If more than maxEntries are left afterwards, further full
    // buckets go, the longest unused first (like MaxEntries in the Go server, there with a sample).
    // sweep() never deletes exhausted buckets: that would lift a block (fail open).
    public function sweep(): void
    {
        $pdo = $this->db->pdo();
        $now = ($this->nowMs)();
        $st = $pdo->prepare('delete from rate_limits where updated_ms <= :cutoff and ' . self::FULL);
        $st->bindValue(':cutoff', $now - self::IDLE_TTL_MS, \PDO::PARAM_INT);
        $st->bindValue(':now', $now, \PDO::PARAM_INT);
        $st->execute();

        $excess = $this->count() - $this->maxEntries;
        if ($excess > 0) {
            $this->evictFull($excess);
        }
    }

    private function count(): int
    {
        return (int) $this->db->pdo()->query('select count(*) from rate_limits')->fetchColumn();
    }

    // Deletes up to $limit buckets that are full again, the longest unused first; returns the count.
    private function evictFull(int $limit): int
    {
        $st = $this->db->pdo()->prepare(
            'delete from rate_limits where bucket in (select bucket from rate_limits where ' . self::FULL
            . ' order by updated_ms, bucket limit :limit)'
        );
        $st->bindValue(':now', ($this->nowMs)(), \PDO::PARAM_INT);
        $st->bindValue(':limit', $limit, \PDO::PARAM_INT);
        $st->execute();
        return $st->rowCount();
    }
}
