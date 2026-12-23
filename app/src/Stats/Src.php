<?php

declare(strict_types=1);

namespace Tokenlore\Stats;

use PDO;
use Tokenlore\Db\Database;

// Source of an analysis (alias r): the individual requests (requests) or their totals per quarter hour (sum_requests,
// Summaries). The same query with the building blocks of this class returns the same numbers from both sources, as long as
// all time boundaries lie on quarter hours (aligned).
final class Src
{
    /** Table with alias r. */
    public readonly string $from;
    /** Number of requests (aggregate). */
    public readonly string $n;
    /** Sum of the tokens of all kinds (aggregate, NULL without rows). */
    public readonly string $tokens;
    /** Local day of work (YYYY-MM-DD) per row. */
    public readonly string $localDay;
    /** Local time of work in Unix seconds per row. */
    public readonly string $localSec;
    /** Point in time in milliseconds per row, for the segments of the time zone (with the totals, the start of the quarter hour). */
    public readonly string $ms;
    /** First and last request (aggregate, milliseconds). */
    public readonly string $first;
    public readonly string $last;
    /** Price class per row (Prices::classSql). */
    public readonly string $class;

    private function __construct(public readonly bool $sum)
    {
        $this->from = $sum ? 'sum_requests r' : 'requests r';
        $this->n = $sum ? 'sum(r.n)' : 'count(*)';
        $this->tokens = $sum ? 'sum(r.i + r.o + r.cc + r.cr)' : 'sum(' . Stats::TOKENS . ')';
        $this->localSec = $sum ? '(r.q * 900 + r.off * 60)' : '(r.ts / 1000 + r.utc_offset_min * 60)';
        $this->localDay = "date({$this->localSec}, 'unixepoch')";
        $this->ms = $sum ? '(r.q * 900000)' : 'r.ts';
        $this->first = $sum ? 'min(r.first_ts)' : 'min(r.ts)';
        $this->last = $sum ? 'max(r.last_ts)' : 'max(r.ts)';
        $this->class = $sum ? 'r.price_class' : Prices::load()->classSql();
    }

    public static function raw(): self
    {
        return new self(false);
    }

    /**
     * The totals, if they are usable for the users $uids (Summaries::usable) and the time range of the filter lies on
     * quarter hours; otherwise the individual requests. $allow false: always the individual requests. Call within the
     * read transaction.
     *
     * @param array<string,mixed> $f filter like Stats::NO_FILTER
     * @param list<int> $uids the users of the analysis
     */
    public static function pick(PDO $pdo, array $f, bool $allow, array $uids): self
    {
        $f += Stats::NO_FILTER;
        foreach (['from', 'to'] as $k) {
            if ($f[$k] !== null && (int) $f[$k] % 900 !== 0) {
                return self::raw();
            }
        }
        return $allow && Summaries::usable($pdo, $uids) ? new self(true) : self::raw();
    }

    /** Continues computing the totals before an analysis (Summaries::prepare), if $allow. */
    public static function prepare(Database $db, bool $allow): void
    {
        if ($allow) {
            (new Summaries($db))->prepare();
        }
    }

    /**
     * Metrics that arise from several values per request (alias r = requests), also for Summaries::recompute:
     * searches and fetches are calls of the tools WebSearch and WebFetch plus those of the server reported in usage;
     * cache_1h_over is what cache_1h has beyond cache_create (only for contradictory values, otherwise 0).
     */
    public const PER_REQUEST = [
        'searches' => "(coalesce(r.web_search, 0) + coalesce((select t.count from request_tools t where t.message_id = r.message_id"
            . " and t.request_id = r.request_id and t.tool = 'WebSearch' and t.user_id = r.user_id), 0))",
        'fetches' => "(coalesce(r.web_fetch, 0) + coalesce((select t.count from request_tools t where t.message_id = r.message_id"
            . " and t.request_id = r.request_id and t.tool = 'WebFetch' and t.user_id = r.user_id), 0))",
        'cache_1h_over' => 'max(coalesce(r.cache_1h, 0) - coalesce(r.cache_create, 0), 0)',
    ];

    /**
     * Sum of a column of the individual requests (input, output, cache_create, cache_read, cache_1h, cache_5m, thinking) or
     * of a metric from PER_REQUEST, 0 without rows.
     */
    public function col(string $c): string
    {
        if (isset(self::PER_REQUEST[$c])) {
            return 'coalesce(sum(' . ($this->sum ? "r.$c" : self::PER_REQUEST[$c]) . '), 0)';
        }
        $map = ['input' => 'i', 'output' => 'o', 'cache_create' => 'cc', 'cache_read' => 'cr', 'cache_1h' => 'c1h', 'cache_5m' => 'c5m', 'thinking' => 'th'];
        return $this->sum ? "coalesce(sum(r.{$map[$c]}), 0)" : "coalesce(sum(r.$c), 0)";
    }

    /**
     * Conditions of the filter without the user condition (alias r); values only as parameters.
     *
     * @param array<string,mixed> $f
     * @return array{0: list<string>, 1: list<int|string>}
     */
    public function conds(array $f): array
    {
        if (!$this->sum) {
            return Stats::filterConds($f);
        }
        $f += Stats::NO_FILTER;
        $conds = [];
        $args = [];
        if ($f['model'] !== '') {
            $conds[] = 'r.model = ?';
            $args[] = (string) $f['model'];
        }
        if ($f['account'] !== '') {
            $conds[] = 'r.account_id = ?';
            $args[] = (string) $f['account'];
        }
        if ($f['unknown_account']) {
            $conds[] = 'r.account_id is null';
        }
        if ($f['device'] !== 0) {
            $conds[] = 'r.device_id = ?';
            $args[] = (int) $f['device'];
        }
        if ($f['from'] !== null) {
            $conds[] = 'r.q >= ?';
            $args[] = intdiv((int) $f['from'], 900);
        }
        if ($f['to'] !== null) {
            $conds[] = 'r.q < ?';
            $args[] = intdiv((int) $f['to'], 900);
        }
        return [$conds, $args];
    }

    /**
     * Whether the segments of the time zone (Stats::segments: from ms, to ms, offset s) lie on quarter hours; otherwise
     * the queries compute from the individual requests in the time of the viewer.
     *
     * @param list<array{int,int,int}> $segments
     */
    public static function aligned(array $segments): bool
    {
        foreach ($segments as [$s, $e, $o]) {
            if (($s !== PHP_INT_MIN && $s % Summaries::Q_MS !== 0) || ($e !== PHP_INT_MAX && $e % Summaries::Q_MS !== 0) || $o % 900 !== 0) {
                return false;
            }
        }
        return true;
    }
}
