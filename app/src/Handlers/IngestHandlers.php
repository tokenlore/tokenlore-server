<?php

declare(strict_types=1);

namespace Tokenlore\Handlers;

use Closure;
use Tokenlore\Audit;
use Tokenlore\Db\Database;
use Tokenlore\Devices\Devices;
use Tokenlore\Http\Middleware;
use Tokenlore\Http\RateLimiter;
use Tokenlore\Http\Request;
use Tokenlore\Http\Response;
use Tokenlore\Http\Router;
use Tokenlore\Ingest\Decoder;
use Tokenlore\Ingest\DeviceRevoked;
use Tokenlore\Ingest\IngestError;
use Tokenlore\Ingest\PluginOutdated;
use Tokenlore\Ingest\Store;
use Tokenlore\Protocol\Limits;
use Tokenlore\RateLimit\Limits as RateLimits;
use Tokenlore\Stats\Summaries;

// Data intake from the plugin: POST /api/plugin/ingest (ingest_handler.go). Order as in the Go server: limit per IP,
// device key, limit per device, content type, lock per device, body limit, decoding with minimum version,
// checking including the signature per line, storing.
// The Go server's concurrency limits (global slots, bodies read) are dropped by design;
// SQLite handles the load. The lock per device lives in device_locks.
final class IngestHandlers
{
    /** How long a lock lasts at most. After a crash it expires instead of blocking the device permanently. */
    public const LOCK_TTL_MS = 120_000;

    private readonly Closure $nowMs;
    private readonly Audit $audit;

    /**
     * @param (callable(): int)|null $nowMs clock in milliseconds (default: system time)
     * @param Audit|null $audit security log (default: error_log)
     */
    public function __construct(
        private readonly Database $db,
        private readonly RateLimiter $limiter,
        ?callable $nowMs = null,
        ?Audit $audit = null,
    ) {
        $this->nowMs = $nowMs === null
            ? static fn(): int => (int) floor(microtime(true) * 1000)
            : Closure::fromCallable($nowMs);
        $this->audit = $audit ?? new Audit();
    }

    /** Adds the route. */
    public static function register(Router $router, Middleware $mw, Database $db, RateLimiter $limiter, ?callable $nowMs = null, ?Audit $audit = null): void
    {
        $h = new self($db, $limiter, $nowMs, $audit);
        $router->add('POST', '/api/plugin/ingest', Middleware::chain(
            $h->handle(...),
            $mw->limitIp('ingest_ip'),
            $h->requireDeviceKey(),
            $h->limitDevice(),
            $mw->jsonOnly(),
            $h->lockDevice(),
            $mw->maxBody(Limits::MAX_BATCH_BYTES),
        ));
    }

    /** Reads the device key from "Authorization: Bearer <key>"; the format is checked before the database. */
    public static function bearerKey(Request $r): ?string
    {
        $h = $r->header('authorization') ?? '';
        if (!str_starts_with($h, 'Bearer ')) {
            return null;
        }
        $key = substr($h, 7);
        return preg_match(Limits::DEVICE_KEY_PATTERN, $key) === 1 ? $key : null;
    }

    /**
     * Checks the device key before anything else; the user (uid), the device (device) and the key hash (key_hash) come
     * only from here. Valid only if neither the key nor the device nor the account (users.disabled_at) is blocked.
     * Otherwise 401 with a reason (see unauthorized). Hash: raw SHA-256 bytes as BLOB (Devices::hashKey).
     */
    private function requireDeviceKey(): Closure
    {
        return fn(callable $next): Closure => function (Request $r, array $p) use ($next): Response {
            $key = self::bearerKey($r);
            if ($key === null) {
                return self::unauthorized('unknown');
            }
            $hash = Devices::hashKey($key);
            [$row, $reason] = $this->keyState($hash);
            if ($row === null) {
                return self::unauthorized($reason);
            }
            return $next($r->withAttr('uid', $row[0])->withAttr('device', $row[1])->withAttr('key_hash', $hash), $p);
        };
    }

    /**
     * State of a key: [[uid, device], ''] if it is valid, otherwise [null, reason]. Reason: 'unknown' (key
     * unknown), 'repaired' (key blocked because the device was paired anew), 'revoked' (key or
     * device blocked in the device view, or account blocked).
     *
     * @return array{0: array{0:int, 1:int}|null, 1: string}
     */
    private function keyState(string $hash): array
    {
        $st = $this->db->pdo()->prepare(
            'select d.user_id, d.id, k.revoked_at, k.revoked_reason, d.revoked_at, u.disabled_at'
            . ' from device_keys k join devices d on d.id = k.device_id join users u on u.id = d.user_id where k.key_hash = ?',
        );
        $st->bindValue(1, $hash, \PDO::PARAM_LOB);
        $st->execute();
        $row = $st->fetch(\PDO::FETCH_NUM);
        $st->closeCursor();
        if ($row === false) {
            return [null, 'unknown'];
        }
        if ($row[2] !== null) {
            return [null, $row[3] === 'repaired' ? 'repaired' : 'revoked'];
        }
        if ($row[4] !== null || $row[5] !== null) {
            return [null, 'revoked'];
        }
        return [[(int) $row[0], (int) $row[1]], ''];
    }

    /** 401 on delivery with a reason, per the protocol {"error":"unauthorized","reason":…}. */
    private static function unauthorized(string $reason): Response
    {
        return Response::json(401, ['error' => 'unauthorized', 'reason' => $reason]);
    }

    /** Rate limit per device (IngestPerKey in the Go server); after requireDeviceKey. */
    private function limitDevice(): Closure
    {
        return fn(callable $next): Closure => function (Request $r, array $p) use ($next): Response {
            if (!$this->limiter->allow('ingest:dev:' . $r->attr('device'), RateLimits::INGEST_PER_KEY, RateLimits::INGEST_PER_KEY_BURST)) {
                $retry = RateLimits::retryAfter(RateLimits::INGEST_PER_KEY);
                return Response::error(429, 'Too many requests')->withHeader('Retry-After', (string) $retry);
            }
            return $next($r, $p);
        };
    }

    /**
     * At most one delivery per device at a time. The lock is a row in device_locks with an expiry time:
     * it is taken only when there is none or the existing one has expired; only your own is released.
     * Taken: 429 with Retry-After 5, like MaxPerDevice in the Go server.
     */
    private function lockDevice(): Closure
    {
        return fn(callable $next): Closure => function (Request $r, array $p) use ($next): Response {
            $dev = (int) $r->attr('device');
            $now = ($this->nowMs)();
            $until = $now + self::LOCK_TTL_MS;
            $pdo = $this->db->pdo();
            $st = $pdo->prepare(
                'insert into device_locks (device_id, until_ms) values (:dev, :until)'
                . ' on conflict (device_id) do update set until_ms = excluded.until_ms where device_locks.until_ms <= :now',
            );
            $st->bindValue(':dev', $dev, \PDO::PARAM_INT);
            $st->bindValue(':until', $until, \PDO::PARAM_INT);
            $st->bindValue(':now', $now, \PDO::PARAM_INT);
            $st->execute();
            if ($st->rowCount() !== 1) {
                return Response::error(429, 'Too many concurrent deliveries')->withHeader('Retry-After', '5');
            }
            try {
                return $next($r, $p);
            } finally {
                $del = $pdo->prepare('delete from device_locks where device_id = ? and until_ms = ?');
                $del->bindValue(1, $dev, \PDO::PARAM_INT);
                $del->bindValue(2, $until, \PDO::PARAM_INT);
                $del->execute();
            }
        };
    }

    /**
     * Accepts a delivery batch: key, type and size are already checked. Then minimum version (426), batch shape,
     * signature per line against the signing keys of the device (first the one of the delivering device key) and
     * content lines (each 400 with path), then storing.
     */
    private function handle(Request $r, array $p): Response
    {
        $now = ($this->nowMs)();
        $hash = (string) $r->attr('key_hash');
        try {
            $b = Decoder::decode($r->body);
            // Via the key, not via the device: if the device has been merged in the meantime, the keys
            // of the remaining device apply (the fallback below also stores there).
            $keys = (new Devices($this->db))->signKeysOfKey($hash);
            $b = Decoder::validate($b, $now, $keys);
        } catch (PluginOutdated) {
            return Response::json(426, ['error' => 'plugin_outdated', 'min_plugin_version' => Limits::MIN_PLUGIN_VERSION]);
        } catch (IngestError $e) {
            // Only path and a fixed message, never content from the batch (not even in the log).
            $this->audit->request($r, 'batch_rejected', (int) $r->attr('uid'), [
                'device' => (int) $r->attr('device'), 'path' => $e->path, 'message' => $e->msg,
            ]);
            $body = ['error' => $e->msg, 'path' => $e->path];
            if ($e->reason !== '') {
                $body['reason'] = $e->reason;
            }
            return Response::json($e->status, $body);
        }
        $store = new Store($this->db);
        try {
            $res = $store->save((int) $r->attr('uid'), (int) $r->attr('device'), $b, $now, $hash);
        } catch (DeviceRevoked) {
            // Blocked or paired anew between the key check and storing; the reason is now on the key.
            [$row, $reason] = $this->keyState($hash);
            if ($row === null || $row[1] === (int) $r->attr('device')) {
                return self::unauthorized($reason === '' ? 'revoked' : $reason);
            }
            // The key is valid, but now belongs to a different device (merged): store there once.
            try {
                $res = $store->save($row[0], $row[1], $b, $now, $hash);
            } catch (DeviceRevoked) {
                [, $reason] = $this->keyState($hash);
                return self::unauthorized($reason === '' ? 'revoked' : $reason);
            }
        }
        // Keep computing the totals for the analysis while they are not finished yet (without cron: every delivery helps).
        (new Summaries($this->db))->prepare();
        // Keys sorted like the Go map.
        return Response::json(200, [
            'accounts' => $res['accounts'],
            'elsewhere_requests' => $res['elsewhere_requests'],
            'flagged_sessions' => $res['flagged_sessions'],
            'known_requests' => $res['known_requests'],
            'legacy_days' => $res['legacy_days'],
            'legacy_rejected_days' => $res['legacy_rejected_days'],
            'requests' => $res['requests'],
            'sessions' => $res['sessions'],
        ]);
    }
}
