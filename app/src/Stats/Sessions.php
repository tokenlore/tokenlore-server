<?php

declare(strict_types=1);

namespace Tokenlore\Stats;

use PDO;
use Tokenlore\Db\Database;
use Tokenlore\Util\Sql;
use Tokenlore\Util\Time;

// Sessions of a user for the "Sessions" page: GET /api/stats/sessions (list in the filter, starts per day)
// and GET /api/stats/sessions/{id} (heartbeat of a session: every request with time and tokens).
// A session counts in the filter if it has at least one request there; duration and size only from those requests.
final class Sessions
{
    /** Maximum number of sessions in the list (the most recent). */
    public const MAX_SESSIONS = 2000;
    /** Maximum number of beats of a session; thinned out evenly beyond that. */
    public const MAX_BEATS = 3000;
    private const ID_PATTERN = '/^[A-Za-z0-9._:-]{1,128}\z/';

    /** @param bool $summaries false: always compute from the individual requests (comparison in tests) */
    public function __construct(private readonly Database $db, private readonly bool $summaries = true)
    {
    }

    /**
     * @param array<string,mixed> $f filter like Stats::NO_FILTER
     * @return array{per_day: list<array{date:string,sessions:int}>, sessions: list<array<string,mixed>>, truncated: bool}
     */
    public function list(int $uid, array $f): array
    {
        Src::prepare($this->db, $this->summaries);
        return $this->db->tx(fn(PDO $pdo): array => $this->listIn($pdo, $uid, $f), false);
    }

    /**
     * @param array<string,mixed> $f
     * @return array{per_day: list<array{date:string,sessions:int}>, sessions: list<array<string,mixed>>, truncated: bool}
     */
    private function listIn(PDO $pdo, int $uid, array $f): array
    {
        $src = Src::pick($pdo, $f, $this->summaries, [$uid]);
        [$conds, $args] = $src->conds($f);
        $where = implode(' and ', array_merge(['r.user_id = ?'], $conds));
        $args = array_merge([$uid], $args);

        $perDay = [];
        // Start day: local day of work of the first request in the filter.
        foreach (Sql::run($pdo, "select d, count(*) as n from (
                select r.session_id, min({$src->localDay}) as d from {$src->from} where $where group by r.session_id)
              group by d order by d", $args) as $row) {
            $perDay[] = ['date' => (string) $row['d'], 'sessions' => (int) $row['n']];
        }

        $sessions = [];
        foreach (Sql::run($pdo, "select r.session_id as id, {$src->first} as a, {$src->last} as b, {$src->n} as n,
                    {$src->tokens} as t, min(r.device_id) as dev, max(d.name) as dname,
                    max(coalesce(s.flagged, 0)) as fl, max(s.flag_reason) as fr
                  from {$src->from}
                  left join devices d on d.id = r.device_id
                  left join sessions s on s.session_id = r.session_id and s.user_id = r.user_id
                 where $where group by r.session_id order by a desc, id limit " . (self::MAX_SESSIONS + 1), $args) as $s) {
            $sessions[] = [
                'id' => (string) $s['id'],
                'start' => Time::isoMs((int) $s['a']),
                'end' => Time::isoMs((int) $s['b']),
                'duration_sec' => intdiv((int) $s['b'] - (int) $s['a'] + 500, 1000),
                'requests' => (int) $s['n'],
                'tokens' => (int) $s['t'],
                'device' => $s['dname'],
                'flagged' => (int) $s['fl'] === 1,
                'flag_reason' => $s['fr'],
            ];
        }
        $truncated = count($sessions) > self::MAX_SESSIONS;
        return ['per_day' => $perDay, 'sessions' => array_slice($sessions, 0, self::MAX_SESSIONS), 'truncated' => $truncated];
    }

    /**
     * Heartbeat of a session of the user (without time range and other filters): start, end, count and per request
     * [milliseconds since start, tokens, index of the model in models]. Null if the user does not have the session.
     *
     * @return array<string,mixed>|null
     */
    public function beats(int $uid, string $id): ?array
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            return null;
        }
        $pdo = $this->db->pdo();
        $head = Sql::run($pdo, 'select min(r.ts) as a, max(r.ts) as b, count(*) as n, sum(' . Stats::TOKENS . ') as t
              from requests r where r.user_id = ? and r.session_id = ?', [$uid, $id])->fetch(PDO::FETCH_ASSOC);
        $n = (int) ($head['n'] ?? 0);
        if ($n === 0) {
            return null;
        }
        $start = (int) $head['a'];
        $k = intdiv($n + self::MAX_BEATS - 1, self::MAX_BEATS);
        $models = [];
        $beats = [];
        foreach (Sql::run($pdo, 'select ts, t, model from (
                select r.ts, ' . Stats::TOKENS . ' as t, r.model, row_number() over (order by r.ts, r.message_id) as i
                  from requests r where r.user_id = ? and r.session_id = ?)
                where (i - 1) % ? = 0 order by i', [$uid, $id, $k]) as $b) {
            $m = (string) $b['model'];
            $mi = array_search($m, $models, true);
            if ($mi === false) {
                $models[] = $m;
                $mi = count($models) - 1;
            }
            $beats[] = [(int) $b['ts'] - $start, (int) $b['t'], $mi];
        }
        return [
            'id' => $id,
            'start' => Time::isoMs($start),
            'end' => Time::isoMs((int) $head['b']),
            'requests' => $n,
            'tokens' => (int) $head['t'],
            'models' => $models,
            'beats' => $beats,
        ];
    }
}
