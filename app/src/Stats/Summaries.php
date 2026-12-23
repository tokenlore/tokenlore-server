<?php

declare(strict_types=1);

namespace Tokenlore\Stats;

use PDO;
use Throwable;
use Tokenlore\Db\Database;
use Tokenlore\Util\Sql;

// Totals per quarter hour for the analysis (tables sum_requests, sum_labels, state in summary_state). requests and
// request_tools remain the source; the totals are an extract that recompute() rewrites completely from the source at
// any time for a series of quarter hours of a user (delete, then insert grouped).
//
// Filling without cron and without the command line: advance() computes in chunks of at most CHUNK requests, each chunk
// its own transaction, until the time is up. It is called before every analysis (prepare) and after every delivery;
// if a call breaks off, the chunk stays unwritten and the next one continues there. First recompute
// (state version ≠ VERSION), then catch up: every request with a rowid above the watermark is not included yet, their
// quarter hours are recomputed. Delivery catches up in the same write operation (afterInsert), merging
// devices moves the totals along (moveDevice). As long as the totals are not finished and caught up, the
// analysis computes from requests (usable).
//
// New metric: add a column via migration, take it into the queries below, raise VERSION.
//
// Amounts are never in the totals, only the price class (Prices::classSql). So a new price applies immediately; only a
// new limit for large requests changes the class, and then advance() recomputes on its own (stamp).
final class Summaries
{
    /** State of the totals; raise it when their content changes: then advance() recomputes everything. */
    public const VERSION = 2;
    /** Maximum number of requests per chunk. */
    public const CHUNK = 10000;
    /** Length of a quarter hour in milliseconds. */
    public const Q_MS = 900000;
    /** Computation time per call of prepare() in seconds. */
    private const BUDGET = 1.5;
    private const TOKENS = '(coalesce(r.input, 0) + coalesce(r.output, 0) + coalesce(r.cache_create, 0) + coalesce(r.cache_read, 0))';
    private const KEY = 'r.user_id, r.ts / 900000, r.model, r.device_id, r.account_id';

    /**
     * Value of summary_state.version for the totals as this code computes them: VERSION and a checksum of the limits for
     * large requests from the price list. If the stored value differs, the totals are outdated.
     */
    public static function stamp(?Prices $prices = null): int
    {
        return (self::VERSION << 32) | crc32((string) json_encode(($prices ?? Prices::load())->thresholds()));
    }

    /** @param int $chunk maximum number of requests per chunk (smaller only in tests) */
    public function __construct(private readonly Database $db, private readonly int $chunk = self::CHUNK)
    {
    }

    /**
     * Continues computing for at most BUDGET seconds before an analysis, if the totals are not finished or not caught up;
     * not within a transaction and not while another one is writing (then the analysis computes from requests).
     * If the computation fails (for example because the webspace has no storage left), the error ends up in the error log and the analysis
     * computes from requests; a delivery is then already stored.
     */
    public function prepare(): void
    {
        try {
            if ($this->db->inTransaction() || self::current($this->db->pdo())) {
                return;
            }
            $this->advance(self::BUDGET);
        } catch (Throwable $e) {
            error_log('tokenlore: statistics totals: ' . $e->getMessage());
        }
    }

    /**
     * Continues computing in chunks, until the totals are finished and caught up or $budget seconds are up (a
     * started chunk is still finished). Does not wait for a write lock. true if everything is finished afterwards.
     */
    public function advance(float $budget): bool
    {
        $pdo = $this->db->pdo();
        $start = microtime(true);
        do {
            $done = $this->step($pdo);
            if ($done === null) {
                return false;
            }
        } while (!$done && microtime(true) - $start < $budget);
        return $done;
    }

    /** One chunk in its own transaction: true finished, false not yet, null database busy. */
    private function step(PDO $pdo): ?bool
    {
        $wait = (int) $pdo->query('PRAGMA busy_timeout')->fetchColumn();
        $pdo->exec('PRAGMA busy_timeout = 0');
        try {
            $pdo->exec('BEGIN IMMEDIATE');
        } catch (Throwable) {
            return null;
        } finally {
            $pdo->exec('PRAGMA busy_timeout = ' . $wait);
        }
        try {
            $done = self::stepIn($pdo, $this->chunk);
            $pdo->exec('COMMIT');
            return $done;
        } catch (Throwable $e) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (Throwable) {
                // The original exception is the more important one.
            }
            throw $e;
        }
    }

    /** One chunk within a write transaction. */
    private static function stepIn(PDO $pdo, int $chunk): bool
    {
        $s = self::state($pdo);
        if ((int) $s['version'] !== self::stamp()) {
            $pdo->exec('delete from sum_requests');
            $pdo->exec('delete from sum_labels');
            $max = (int) $pdo->query('select coalesce(max(rowid), 0) from requests')->fetchColumn();
            Sql::run($pdo, 'update summary_state set version = ?, ready = 0, cursor_user = 0, cursor_q = ?, watermark = ?',
                [self::stamp(), PHP_INT_MIN, $max]);
            return false;
        }
        if ((int) $s['ready'] === 0) {
            self::buildChunk($pdo, (int) $s['cursor_user'], (int) $s['cursor_q'], $chunk);
            return false;
        }
        return self::catchUp($pdo, $chunk);
    }

    /** Recomputes at most the next $chunk requests, starting at (user, quarter hour), and moves the pointer forward. */
    private static function buildChunk(PDO $pdo, int $user, int $q, int $chunk): void
    {
        if ($q === PHP_INT_MIN) {
            $next = Sql::run($pdo, 'select min(user_id) from requests where user_id > ?', [$user])->fetchColumn();
            if ($next === null || $next === false) {
                $pdo->exec('update summary_state set ready = 1');
                return;
            }
            $user = (int) $next;
            $first = (int) Sql::run($pdo, 'select ts from requests where user_id = ? order by ts limit 1', [$user])->fetchColumn();
            $q = intdiv($first, self::Q_MS);
        }
        $cut = Sql::run($pdo, 'select ts from requests where user_id = ? and ts >= ? order by ts limit 1 offset ' . $chunk,
            [$user, $q * self::Q_MS])->fetchColumn();
        if ($cut === false) {
            self::recompute($pdo, $user, $q, PHP_INT_MAX);
            Sql::run($pdo, 'update summary_state set cursor_user = ?, cursor_q = ?', [$user, PHP_INT_MIN]);
            return;
        }
        $end = max($q + 1, intdiv((int) $cut, self::Q_MS));
        self::recompute($pdo, $user, $q, $end);
        Sql::run($pdo, 'update summary_state set cursor_user = ?, cursor_q = ?', [$user, $end]);
    }

    /**
     * Catches up the requests with a rowid above the watermark, at most $limit (0: all): their quarter hours are
     * recomputed. true if nothing is missing afterwards.
     */
    private static function catchUp(PDO $pdo, int $limit): bool
    {
        $w = (int) $pdo->query('select watermark from summary_state')->fetchColumn();
        $max = (int) $pdo->query('select coalesce(max(rowid), 0) from requests')->fetchColumn();
        if ($max <= $w) {
            return true;
        }
        $to = $limit > 0 ? min($max, $w + $limit) : $max;
        $buckets = [];
        foreach (Sql::run($pdo, 'select distinct user_id, ts / 900000 as q from requests where rowid > ? and rowid <= ? order by 1, 2', [$w, $to]) as $b) {
            $buckets[(int) $b['user_id']][] = (int) $b['q'];
        }
        foreach ($buckets as $user => $qs) {
            // Consecutive quarter hours in one go.
            $a = $qs[0];
            $prev = $a;
            foreach (array_slice($qs, 1) as $qq) {
                if ($qq !== $prev + 1) {
                    self::recompute($pdo, $user, $a, $prev + 1);
                    $a = $qq;
                }
                $prev = $qq;
            }
            self::recompute($pdo, $user, $a, $prev + 1);
        }
        Sql::run($pdo, 'update summary_state set watermark = ?', [$to]);
        return $to >= $max;
    }

    /**
     * Rewrites the totals of the user for the quarter hours [$from, $to) fresh from requests and request_tools.
     * PHP_INT_MAX as $to: up to the end.
     */
    public static function recompute(PDO $pdo, int $user, int $from, int $to): void
    {
        $end = $to === PHP_INT_MAX ? PHP_INT_MAX : $to * self::Q_MS;
        $args = [$user, $from * self::Q_MS, $end];
        Sql::run($pdo, 'delete from sum_requests where user_id = ? and q >= ? and q < ?', [$user, $from, $to]);
        Sql::run($pdo, "delete from sum_labels where user_id = ? and kind in ('stop', 'agent', 'miss', 'tool') and q >= ? and q < ?", [$user, $from, $to]);
        $where = 'r.user_id = ? and r.ts >= ? and r.ts < ?';
        $tok = self::TOKENS;
        $class = Prices::load()->classSql();
        $per = Src::PER_REQUEST;
        $key = 'user_id, q, off, model, device_id, account_id, session_id, price_class';
        Sql::run($pdo, "insert into sum_requests ($key, n, i, o, cc, cr, c1h, c5m, th, sub, n_think, misses,
                n_plugin, t_plugin, n_agent, t_agent, n_sub, t_sub, first_ts, last_ts, max_o, max_o_ts,
                searches, fetches, cache_1h_over)
            select $key, count(*), sum(coalesce(input, 0)), sum(o0), sum(coalesce(cache_create, 0)), sum(coalesce(cache_read, 0)),
                sum(coalesce(cache_1h, 0)), sum(coalesce(cache_5m, 0)), sum(coalesce(thinking, 0)),
                sum(case when subagent then 1 else 0 end), sum(thinking_duration_ms is not null), sum(cache_miss_reason is not null),
                sum(k = 'plugin'), sum(case when k = 'plugin' then t else 0 end),
                sum(k = 'agent'), sum(case when k = 'agent' then t else 0 end),
                sum(k = 'subagent'), sum(case when k = 'subagent' then t else 0 end),
                min(ts), max(ts), max(o0), min(case when o0 = mo then ts end),
                sum(searches), sum(fetches), sum(cache_1h_over)
            from (select *, max(o0) over (partition by $key) as mo from (
                select r.user_id, r.ts / 900000 as q, r.utc_offset_min as off, r.model, r.device_id, r.account_id, r.session_id,
                    r.ts, r.input, coalesce(r.output, 0) as o0, r.cache_create, r.cache_read, r.cache_1h, r.cache_5m, r.thinking,
                    r.subagent, r.thinking_duration_ms, r.cache_miss_reason, $tok as t,
                    case when r.attribution_plugin is not null then 'plugin' when r.attribution_agent is not null then 'agent'
                         when r.subagent then 'subagent' else 'main' end as k,
                    $class as price_class, {$per['searches']} as searches, {$per['fetches']} as fetches,
                    {$per['cache_1h_over']} as cache_1h_over
                from requests r where $where))
            group by $key", $args);
        $lab = 'insert into sum_labels (user_id, q, model, device_id, account_id, kind, label, plugin, n, t, cnt) ';
        $k = self::KEY;
        Sql::run($pdo, $lab . "select $k, 'stop', r.stop_reason, null, count(*), 0, 0
            from requests r where $where group by $k, r.stop_reason", $args);
        Sql::run($pdo, $lab . "select $k, 'agent', coalesce(r.attribution_agent, r.attribution_plugin), max(r.attribution_plugin), count(*), sum($tok), 0
            from requests r where $where and coalesce(r.attribution_agent, r.attribution_plugin) is not null
            group by $k, coalesce(r.attribution_agent, r.attribution_plugin)", $args);
        Sql::run($pdo, $lab . "select $k, 'miss', r.cache_miss_reason, null, count(*), 0, 0
            from requests r where $where and r.cache_miss_reason is not null group by $k, r.cache_miss_reason", $args);
        Sql::run($pdo, $lab . "select $k, 'tool', t.tool, null, 0, 0, sum(t.count)
            from requests r join request_tools t on t.user_id = r.user_id and t.message_id = r.message_id and t.request_id = r.request_id
            where $where group by $k, t.tool", $args);
    }

    /**
     * After inserting requests, in the same write transaction: catches the totals up if they are finished,
     * at most $limit requests. What was delivered during a recomputation can be more; prepare() fetches that
     * after the delivery and before the analyses in chunks, until then the analyses compute from requests.
     */
    public static function afterInsert(PDO $pdo, int $limit = self::CHUNK): void
    {
        $s = self::state($pdo);
        if ((int) $s['version'] === self::stamp() && (int) $s['ready'] === 1) {
            self::catchUp($pdo, $limit);
        }
    }

    /** When merging devices, in the same write transaction: the totals of $from belong to $into afterwards. */
    public static function moveDevice(PDO $pdo, int $uid, int $into, int $from): void
    {
        foreach (['sum_requests', 'sum_labels'] as $t) {
            Sql::run($pdo, "update $t set device_id = ? where user_id = ? and device_id = ?", [$into, $uid, $from]);
        }
    }

    /** Discards the totals; advance() recomputes them from scratch afterwards (admin: "Recalculate totals"). */
    public function reset(): void
    {
        $this->db->pdo()->exec('update summary_state set version = 0, ready = 0');
    }

    /**
     * Whether the analysis may use the totals for the users $uids: finished, at the current state, caught up, and none
     * of these users has a request with an offset outside the quarter hours ($uids empty: across all users). Call within
     * the read transaction of the analysis (same state as the queries).
     *
     * @param list<int> $uids
     */
    public static function usable(PDO $pdo, array $uids = []): bool
    {
        return self::current($pdo) && !self::odd($pdo, $uids);
    }

    /**
     * Whether one of the users (empty: any one) has a request with an offset outside the quarter hours; reads only the
     * partial index requests_odd_offset_idx.
     *
     * @param list<int> $uids
     */
    private static function odd(PDO $pdo, array $uids): bool
    {
        $in = $uids === [] ? '' : ' and user_id in (' . implode(', ', array_fill(0, count($uids), '?')) . ')';
        return (int) Sql::run($pdo, "select exists(select 1 from requests where utc_offset_min % 15 <> 0$in)", array_values($uids))->fetchColumn() === 1;
    }

    private static function current(PDO $pdo): bool
    {
        $s = self::state($pdo);
        if ((int) $s['version'] !== self::stamp() || (int) $s['ready'] !== 1) {
            return false;
        }
        return (int) $s['watermark'] >= (int) $pdo->query('select coalesce(max(rowid), 0) from requests')->fetchColumn();
    }

    /**
     * State for the admin page: ready (finished and caught up), progress (0 to 1, share of the requests already included)
     * and unused (finished, but not used for at least one user because of an offset outside the quarter hours).
     *
     * @return array{ready: bool, progress: float, unused: bool}
     */
    public function status(): array
    {
        $pdo = $this->db->pdo();
        if (self::current($pdo)) {
            return ['ready' => true, 'progress' => 1.0, 'unused' => self::odd($pdo, [])];
        }
        $s = self::state($pdo);
        $total = (int) $pdo->query('select count(*) from requests')->fetchColumn();
        if ($total === 0) {
            return ['ready' => false, 'progress' => 0.0, 'unused' => false];
        }
        if ((int) $s['version'] !== self::stamp()) {
            return ['ready' => false, 'progress' => 0.0, 'unused' => false];
        }
        if ((int) $s['ready'] === 1) {
            $missing = (int) Sql::run($pdo, 'select count(*) from requests where rowid > ?', [(int) $s['watermark']])->fetchColumn();
            return ['ready' => false, 'progress' => 1 - $missing / $total, 'unused' => false];
        }
        $user = (int) $s['cursor_user'];
        $q = (int) $s['cursor_q'];
        $done = (int) Sql::run($pdo, 'select count(*) from requests where user_id < ?', [$user])->fetchColumn();
        if ($q === PHP_INT_MIN) {
            $done += (int) Sql::run($pdo, 'select count(*) from requests where user_id = ?', [$user])->fetchColumn();
        } else {
            $done += (int) Sql::run($pdo, 'select count(*) from requests where user_id = ? and ts < ?', [$user, $q * self::Q_MS])->fetchColumn();
        }
        return ['ready' => false, 'progress' => min(1.0, $done / $total), 'unused' => false];
    }

    /** @return array<string,mixed> */
    private static function state(PDO $pdo): array
    {
        return $pdo->query('select * from summary_state where id = 1')->fetch(PDO::FETCH_ASSOC);
    }
}
