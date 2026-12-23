<?php

declare(strict_types=1);

namespace Tokenlore\Stats;

use PDO;
use Tokenlore\Db\Database;
use Tokenlore\Util\Sql;
use Tokenlore\Util\Time;

// Technik eines Nutzers für die Seite „Technik“: GET /api/stats/tech. Zwischenspeicher je Tag (gelesen,
// geschrieben 1 h / 5 min, frisch), Fehlgriffe nach Grund und je Tag, Websuchen und abgerufene Webseiten je Tag, Fehler und
// Limits als Liste.
// Fehlerzeilen haben kein Modell; ein Modellfilter gilt für sie nicht.
final class Tech
{
    /** Höchstzahl der Fehler in der Liste (die jüngsten). */
    public const MAX_ERRORS = 2000;

    /** @param bool $summaries false: immer aus den Einzelanfragen rechnen (Vergleich in Tests) */
    public function __construct(private readonly Database $db, private readonly bool $summaries = true)
    {
    }

    /**
     * @param array<string,mixed> $f Filter wie Stats::NO_FILTER
     * @return array<string,mixed>
     */
    public function forUser(int $uid, array $f): array
    {
        Src::prepare($this->db, $this->summaries);
        return $this->db->tx(fn(PDO $pdo): array => $this->forUserIn($pdo, $uid, $f), false);
    }

    /**
     * @param array<string,mixed> $f
     * @return array<string,mixed>
     */
    private function forUserIn(PDO $pdo, int $uid, array $f): array
    {
        $src = Src::pick($pdo, $f, $this->summaries, [$uid]);
        [$conds, $args] = $src->conds($f);
        $where = implode(' and ', array_merge(['r.user_id = ?'], $conds));
        $args = array_merge([$uid], $args);
        $miss = $src->sum ? 'sum(r.misses)' : 'sum(r.cache_miss_reason is not null)';

        $perDay = [];
        foreach (Sql::run($pdo, "select {$src->localDay} as d, {$src->n} as n,
                    {$src->col('input')} as fresh, {$src->col('cache_read')} as rd,
                    {$src->col('cache_1h')} as w1h, {$src->col('cache_5m')} as w5m,
                    {$src->col('cache_create')} as wr, $miss as miss,
                    {$src->col('searches')} as searches, {$src->col('fetches')} as fetches
                  from {$src->from} where $where group by d order by d", $args) as $row) {
            $perDay[] = [
                'date' => (string) $row['d'], 'requests' => (int) $row['n'], 'fresh' => (int) $row['fresh'],
                'read' => (int) $row['rd'], 'write' => (int) $row['wr'], 'write_1h' => (int) $row['w1h'],
                'write_5m' => (int) $row['w5m'], 'misses' => (int) $row['miss'],
                'searches' => (int) $row['searches'], 'fetches' => (int) $row['fetches'],
            ];
        }

        $misses = [];
        $missSql = $src->sum
            ? "select r.label as k, sum(r.n) as n from sum_labels r where r.kind = 'miss' and $where group by k order by n desc, k"
            : "select r.cache_miss_reason as k, count(*) as n from requests r
                  where $where and r.cache_miss_reason is not null group by k order by n desc, k";
        foreach (Sql::run($pdo, $missSql, $args) as $row) {
            $misses[] = ['reason' => (string) $row['k'], 'requests' => (int) $row['n']];
        }

        [$econds, $eargs] = Stats::filterConds(['model' => ''] + $f);
        $ewhere = implode(' and ', array_merge(['r.user_id = ?'], $econds));
        $errors = [];
        foreach (Sql::run($pdo, "select r.ts, r.utc_offset_min as o, r.api_error_status as st, r.error as e,
                    r.rate_limit_type as lt, r.limit_status as ls, r.subagent as sa
                  from request_errors r where $ewhere order by r.ts desc limit " . (self::MAX_ERRORS + 1),
            array_merge([$uid], $eargs)) as $row) {
            $local = intdiv((int) $row['ts'], 1000) + (int) $row['o'] * 60;
            $errors[] = [
                'ts' => Time::isoMs((int) $row['ts']),
                'date' => gmdate('Y-m-d', $local),
                'hour' => (int) gmdate('G', $local),
                'weekday' => ((int) gmdate('N', $local)) - 1,
                'status' => $row['st'] === null ? null : (int) $row['st'],
                'error' => $row['e'],
                'limit' => $row['lt'],
                'limit_status' => $row['ls'],
                'subagent' => (int) $row['sa'] === 1,
            ];
        }
        $truncated = count($errors) > self::MAX_ERRORS;
        return [
            'per_day' => $perDay,
            'misses' => $misses,
            'errors' => array_slice($errors, 0, self::MAX_ERRORS),
            'errors_truncated' => $truncated,
        ];
    }
}
