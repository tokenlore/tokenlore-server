<?php

declare(strict_types=1);

namespace Tokenlore\Stats;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOStatement;
use Tokenlore\Db\Database;
use Tokenlore\Protocol\Limits;
use Tokenlore\Util\Parse;
use Tokenlore\Util\Sql;
use Tokenlore\Util\Time;

// Metrics per user and filter from the individual requests (like internal/stats and stats_handlers.go in the Go server).
// The legacy data (stats-cache) is never summed up with individual requests, but shown separately.
//
// Time computation: requests.ts are Unix milliseconds. Day clock, weekly rhythm, active days and streaks count in the
// local time of the work (ts plus utc_offset_min of the request). The day series counts in the time zone of the viewer;
// SQLite knows no time zones, so PHP computes the segments of the zone with the same offset within the time range of the data
// (DateTimeZone::getTransitions), and the query assigns each request to its segment.
//
// A filter is an array like NO_FILTER: from/to in Unix seconds (from inclusive, to exclusive), tz an IANA name.
final class Stats
{
    public const NO_FILTER = [
        'model' => '', 'account' => '', 'unknown_account' => false, 'device' => 0, 'from' => null, 'to' => null, 'tz' => 'UTC',
    ];

    /** Local day of work (like the view daily_model_usage). */
    public const LOCAL_DAY = "date(r.ts / 1000 + r.utc_offset_min * 60, 'unixepoch')";
    /** Local time of the work in Unix seconds. */
    private const LOCAL_SEC = '(r.ts / 1000 + r.utc_offset_min * 60)';
    public const TOKENS = '(coalesce(r.input, 0) + coalesce(r.output, 0) + coalesce(r.cache_create, 0) + coalesce(r.cache_read, 0))';

    /** Days per time range key; 0 = everything. "custom" reads from and to (days, inclusive). */
    private const RANGE_DAYS = ['today' => 1, '7d' => 7, '30d' => 30, 'all' => 0];
    private const DATE_PATTERN = '/^\d{4}-\d{2}-\d{2}\z/';
    /** Longest selectable custom time range in days (about ten years). */
    private const MAX_CUSTOM_DAYS = 3660;
    private const TZ_PATTERN = '/^[A-Za-z0-9_+\-\/]{1,64}\z/';

    /** @var array<string,int>|null */
    private static ?array $zones = null;

    private readonly Closure $clock;

    /** Whether the last analysis computed from the totals (Summaries); for tests. */
    public bool $usedSummaries = false;

    /**
     * @param (callable(): int)|null $clock Unix seconds (default: time())
     * @param bool $summaries false: always compute from the individual requests (comparison in tests)
     */
    public function __construct(private readonly Database $db, ?callable $clock = null, private readonly bool $summaries = true)
    {
        $this->clock = $clock === null ? time(...) : Closure::fromCallable($clock);
    }

    /**
     * Answer of GET /api/stats for a user: reads range, tz and the filters from $query
     * (query parameters like $_GET). Throws ParamError on invalid parameters.
     *
     * @param array<string,mixed> $query
     * @return array<string,mixed>
     */
    public function forUser(int $uid, array $query): array
    {
        return $this->forUsers([$uid], $query);
    }

    /**
     * Like forUser, but summed over several users (team overview). Sessions count separately per user.
     *
     * @param list<int> $uids
     * @param array<string,mixed> $query
     * @return array<string,mixed>
     */
    public function forUsers(array $uids, array $query): array
    {
        $now = ($this->clock)();
        [$f, $key] = self::parseQuery($query, $now);
        $res = $this->compute($uids, $f);
        $hasData = $res['requests'] > 0 || $this->hasData($uids);

        $headline = ['kind' => 'empty', 'total_tokens' => $res['tokens']['total'], 'top_model' => null, 'top_share' => null, 'has_data' => $hasData];
        if ($res['requests'] > 0 && $res['models'] !== []) {
            $top = $res['models'][0];
            foreach ($res['models'] as $m) {
                if ($m['tokens'] > $top['tokens']) {
                    $top = $m;
                }
            }
            $total = $res['tokens']['total'];
            $headline['kind'] = 'total';
            $headline['top_model'] = $top['model'];
            $headline['top_share'] = $total > 0 ? $top['tokens'] / (float) $total : 0.0;
        }
        return ['range' => self::rangeOut($key, $f, $now)] + $res + ['headline' => $headline];
    }

    /**
     * Tokens per kind, requests, sessions, active days and longest session per user in the filter, for the team overview (all members). Every user from $uids
     * is in it, also without requests (then with 0), sorted by tokens descending, on a tie by name.
     *
     * @param list<int> $uids
     * @param array<string,mixed> $query like forUsers
     * @return list<array{user_id: int, username: string, input: int, output: int, cache_create: int, cache_read: int, total: int, requests: int, sessions: int, active_days: int, longest_session_sec: int}>
     */
    public function byUser(array $uids, array $query): array
    {
        [$f] = self::parseQuery($query, ($this->clock)());
        if ($uids === []) {
            return [];
        }
        Src::prepare($this->db, $this->summaries);
        return $this->db->tx(fn(PDO $pdo): array => $this->byUserIn($pdo, $uids, $f), false);
    }

    /**
     * @param list<int> $uids
     * @param array<string,mixed> $f
     * @return list<array<string,mixed>>
     */
    private function byUserIn(PDO $pdo, array $uids, array $f): array
    {
        $src = Src::pick($pdo, $f, $this->summaries, $uids);
        $this->usedSummaries = $src->sum;
        [$uc, $ua] = self::userCond('u.id', $uids);
        [$fc, $fa] = $src->conds($f);
        $join = implode(' and ', array_merge(['r.user_id = u.id'], $fc));
        $out = [];
        // Longest session per user (distance from the first to the last request), in the same filter.
        $longest = [];
        foreach (Sql::run($pdo, "select u.id, {$src->last} - {$src->first} as d
              from users u join {$src->from} on $join where $uc group by u.id, r.session_id", array_merge($fa, $ua)) as $row) {
            $longest[(int) $row['id']] = max($longest[(int) $row['id']] ?? 0, (int) $row['d']);
        }
        $n = $src->sum ? 'coalesce(sum(r.n), 0)' : 'count(r.user_id)';
        foreach (Sql::run($pdo, "select u.id, u.username, $n as n, count(distinct r.session_id) as s,
                count(distinct {$src->localDay}) as days,
                {$src->col('input')} as i, {$src->col('output')} as o,
                {$src->col('cache_create')} as cc, {$src->col('cache_read')} as cr
              from users u left join {$src->from} on $join
             where $uc group by u.id, u.username", array_merge($fa, $ua)) as $row) {
            [$in, $o, $cc, $cr] = [(int) $row['i'], (int) $row['o'], (int) $row['cc'], (int) $row['cr']];
            $out[] = [
                'user_id' => (int) $row['id'], 'username' => (string) $row['username'],
                'input' => $in, 'output' => $o, 'cache_create' => $cc, 'cache_read' => $cr,
                'total' => $in + $o + $cc + $cr, 'requests' => (int) $row['n'], 'sessions' => (int) $row['s'],
                'active_days' => (int) $row['days'], 'longest_session_sec' => intdiv(($longest[(int) $row['id']] ?? 0) + 500, 1000),
            ];
        }
        usort($out, static fn(array $a, array $b): int => $b['total'] <=> $a['total'] ?: strcmp($a['username'], $b['username']));
        return $out;
    }

    /**
     * Reads range, tz and the filters model, account or unknown_account, device; set filters apply together
     * (intersection), only account and unknown_account exclude each other. from is the local midnight of
     * "today − (N−1) days" in tz, to stays null. Values that are not texts (model[]=…) count as not set.
     *
     * @param array<string,mixed> $query
     * @return array{0: array<string,mixed>, 1: string} filter and time range key
     */
    public static function parseQuery(array $query, int $now): array
    {
        $get = static fn(string $k): ?string => is_string($query[$k] ?? null) ? $query[$k] : null;
        $f = self::NO_FILTER;

        $key = $get('range') ?? '30d';
        if ($key !== 'custom' && !array_key_exists($key, self::RANGE_DAYS)) {
            throw new ParamError('range', 'invalid_range');
        }
        $days = self::RANGE_DAYS[$key] ?? 0;

        $f['tz'] = $get('tz') ?? 'UTC';
        // Only region names (with /) and UTC: abbreviations like CET are interpreted differently by time zone libraries.
        if (preg_match(self::TZ_PATTERN, $f['tz']) !== 1 || ($f['tz'] !== 'UTC' && !str_contains($f['tz'], '/'))) {
            throw new ParamError('tz', 'invalid_timezone');
        }
        $zone = self::zone($f['tz']) ?? throw new ParamError('tz', 'unknown_timezone');

        $n = 0;
        if (($v = $get('model')) !== null) {
            if (preg_match(Limits::MODEL_PATTERN, $v) !== 1) {
                throw new ParamError('model', 'invalid_model');
            }
            $f['model'] = $v;
        }
        if (($v = $get('account')) !== null) {
            $n++;
            if (preg_match(Limits::ID_PATTERN, $v) !== 1) {
                throw new ParamError('account', 'invalid_account_id');
            }
            $f['account'] = $v;
        }
        if (($v = $get('unknown_account')) !== null) {
            $n++;
            if ($v !== '1') {
                throw new ParamError('unknown_account', 'invalid_unknown_account');
            }
            $f['unknown_account'] = true;
        }
        if (($v = $get('device')) !== null) {
            $id = Parse::positiveInt($v) ?? throw new ParamError('device', 'invalid_device_id');
            $f['device'] = $id;
        }
        if ($n > 1) {
            throw new ParamError('filter', 'filter_conflict');
        }

        if ($key === 'custom') {
            [$f['from'], $f['to']] = self::customRange($get('from'), $get('to'), $zone);
        } elseif ($days > 0) {
            $today = (new DateTimeImmutable('@' . $now))->setTimezone($zone)->format('Y-m-d');
            $first = (new DateTimeImmutable($today, new DateTimeZone('UTC')))->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
            $f['from'] = (new DateTimeImmutable($first . ' 00:00:00', $zone))->getTimestamp();
        }
        return [$f, $key];
    }

    /**
     * Time range for the response (range). End: now, for a custom time range in the past the last second
     * of its last day.
     *
     * @param array<string,mixed> $f filter from parseQuery
     * @return array{key: string, from: ?string, to: string}
     */
    public static function rangeOut(string $key, array $f, int $now): array
    {
        $end = $f['to'] === null ? $now : min($now, (int) $f['to'] - 1);
        return ['key' => $key, 'from' => $f['from'] === null ? null : Time::isoSec($f['from']), 'to' => Time::isoSec($end)];
    }

    /**
     * Custom time range: from and to are days (YYYY-MM-DD) in the time zone, both inclusive. Results in from as the local
     * midnight of the first day and to as the local midnight after the last day (exclusive), in Unix seconds.
     *
     * @return array{0: int, 1: int}
     */
    private static function customRange(?string $from, ?string $to, DateTimeZone $zone): array
    {
        $day = static function (?string $v, string $name): DateTimeImmutable {
            if ($v === null || preg_match(self::DATE_PATTERN, $v) !== 1) {
                throw new ParamError($name, 'invalid_day');
            }
            $d = DateTimeImmutable::createFromFormat('!Y-m-d', $v, new DateTimeZone('UTC'));
            // The last day of four-digit years has no following day YYYY-MM-DD, which the end below needs.
            if ($d === false || $d->format('Y-m-d') !== $v || $v === '9999-12-31') {
                throw new ParamError($name, 'day_not_exist');
            }
            return $d;
        };
        $a = $day($from, 'from');
        $b = $day($to, 'to');
        if ($b < $a) {
            throw new ParamError('to', 'end_before_start');
        }
        if ((int) $a->diff($b)->days >= self::MAX_CUSTOM_DAYS) {
            throw new ParamError('to', 'range_too_long');
        }
        $start = (new DateTimeImmutable($a->format('Y-m-d') . ' 00:00:00', $zone))->getTimestamp();
        $end = (new DateTimeImmutable($b->modify('+1 day')->format('Y-m-d') . ' 00:00:00', $zone))->getTimestamp();
        return [$start, $end];
    }

    /**
     * Time zone only if PHP knows the name exactly like this (including old names); otherwise null. PHP would also
     * accept "europe/berlin" or abbreviations that Go and PostgreSQL interpret differently.
     */
    public static function zone(string $tz): ?DateTimeZone
    {
        self::$zones ??= array_flip(DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC));
        if (!isset(self::$zones[$tz])) {
            return null;
        }
        try {
            return new DateTimeZone($tz);
        } catch (\Exception) {
            return null;
        }
    }

    /** Maximum number of points in thinking_points. */
    private const THINKING_POINTS = 400;

    /**
     * Requests and tokens per caller (main, subagent, agent, plugin), missing ones with 0.
     *
     * @param list<array<string,mixed>> $rows rows with k, n, t
     * @return array<string,array{requests:int,tokens:int}>
     */
    private static function callers(array $rows): array
    {
        $out = [];
        foreach (['main', 'subagent', 'agent', 'plugin'] as $k) {
            $out[$k] = ['requests' => 0, 'tokens' => 0];
        }
        foreach ($rows as $r) {
            $out[(string) $r['k']] = ['requests' => (int) $r['n'], 'tokens' => (int) $r['t']];
        }
        return $out;
    }

    /**
     * All metrics of the users for the filter, in the JSON fields of GET /api/stats (without range and headline).
     * Every query is bound to the users; all run in one read transaction (one state of the data).
     *
     * @param list<int> $uids
     * @param array<string,mixed> $filter subset of the array NO_FILTER
     * @return array<string,mixed>
     */
    public function compute(array $uids, array $filter): array
    {
        $f = $filter + self::NO_FILTER;
        $zone = $f['tz'] === '' ? new DateTimeZone('UTC') : self::zone((string) $f['tz']);
        if ($zone === null) {
            throw new ParamError('tz', 'unknown_timezone');
        }
        Src::prepare($this->db, $this->summaries);
        // Read transaction (BEGIN): all partial queries see the same state.
        return $this->db->tx(fn(PDO $pdo): array => $this->computeIn($pdo, array_values($uids), $f, $zone), false);
    }

    /**
     * @param list<int> $uids
     * @param array<string,mixed> $f
     * @return array<string,mixed>
     */
    private function computeIn(PDO $pdo, array $uids, array $f, DateTimeZone $zone): array
    {
        $src = Src::pick($pdo, $f, $this->summaries, $uids);
        $this->usedSummaries = $src->sum;
        $raw = Src::raw();
        [$uc, $ua] = self::userCond('r.user_id', $uids);
        [$fc, $fa] = $src->conds($f);
        $cond = implode(' and ', array_merge([$uc], $fc));
        $args = array_merge($ua, $fa);
        // Condition on requests (alias r) for the queries that always read the individual requests.
        [$rfc, $rfa] = $raw->conds($f);
        $rcond = implode(' and ', array_merge([$uc], $rfc));
        $rargs = array_merge($ua, $rfa);
        $from = $src->from;
        $tok = $src->tokens;
        // Several users can have the same session identifier.
        $session = count($uids) === 1 ? 'r.session_id' : "r.user_id || ':' || r.session_id";
        $sub = $src->sum ? 'coalesce(sum(r.sub), 0)' : 'coalesce(sum(case when r.subagent then 1 else 0 end), 0)';

        $row = Sql::run($pdo, "select {$src->n} as n, count(distinct $session) as s,
                {$src->col('input')} as i, {$src->col('output')} as o,
                {$src->col('cache_create')} as cc, {$src->col('cache_read')} as cr,
                {$src->col('thinking')} as th, $sub as sub,
                {$src->first} as first, {$src->last} as last
              from $from where $cond", $args)->fetch(PDO::FETCH_ASSOC);
        $n = (int) $row['n'];
        [$in, $out, $cc, $cr] = [(int) $row['i'], (int) $row['o'], (int) $row['cc'], (int) $row['cr']];
        $res = [
            'requests' => $n,
            'sessions' => (int) $row['s'],
            'tokens' => ['input' => $in, 'output' => $out, 'cache_create' => $cc, 'cache_read' => $cr, 'total' => $in + $out + $cc + $cr],
            'active_days' => 0,
            'longest_streak' => 0,
            'record_day' => null,
            'longest_session_sec' => 0,
            'first_activity' => $n > 0 ? Time::isoMs((int) $row['first']) : null,
            'last_activity' => $n > 0 ? Time::isoMs((int) $row['last']) : null,
            'models' => [],
            'daily' => [],
            'daily_kinds' => [],
            'hourly_kinds' => array_fill(0, 24, ['input' => 0, 'output' => 0, 'cache_create' => 0, 'cache_read' => 0]),
            'by_device' => [],
            'by_account' => [],
            'legacy' => null,
            'clock' => array_fill(0, 24, 0),
            'week' => array_fill(0, 7, 0),
            'cache_ratio' => self::ratio($cr, $in + $cc + $cr),
            'subagent_share' => self::ratio((int) $row['sub'], $n),
            'thinking_share' => self::ratio((int) $row['th'], $out),
            'longest_answer' => null,
            'tools' => [],
            'callers' => self::callers([]),
            'agents' => [],
            'stop_reasons' => [],
            'thinking_points' => [],
            'badges' => [],
        ];

        if ($n > 0) {
            // Longest session in seconds, rounded like numeric::bigint in PostgreSQL.
            $ms = (int) Sql::run($pdo, "select coalesce(max(d), 0) from (
                    select {$src->last} - {$src->first} as d from $from where $cond group by r.user_id, r.session_id)", $args)->fetchColumn();
            $res['longest_session_sec'] = intdiv($ms + 500, 1000);

            foreach (Sql::run($pdo, "select r.model, $tok as t, {$src->n} as n
                    from $from where $cond group by r.model order by t desc, r.model", $args) as $m) {
                $res['models'][] = ['model' => $m['model'], 'tokens' => (int) $m['t'], 'requests' => (int) $m['n']];
            }

            // Pattern of the person: local days of work.
            $workDays = self::days(Sql::run($pdo, "select {$src->localDay} as d, $tok as t, {$src->n} as n
                    from $from where $cond group by d order by d", $args));
            $res['active_days'] = count($workDays);
            $res['longest_streak'] = self::longestStreak($workDays);
            foreach ($workDays as $d) {
                if ($res['record_day'] === null || $d['tokens'] > $res['record_day']['tokens']) {
                    $res['record_day'] = $d;
                }
            }

            // Day series in the time zone of the viewer: segments with the same offset as table z. If they do not lie
            // on quarter hours, these three queries compute from the individual requests.
            $segments = self::segments($zone, (int) $row['first'], (int) $row['last']);
            [$zs, $zc, $za] = Src::aligned($segments) ? [$src, $cond, $args] : [$raw, $rcond, $rargs];
            $values = implode(', ', array_fill(0, count($segments), '(?, ?, ?)'));
            $zargs = array_merge(array_merge(...$segments), $za);
            $res['daily'] = self::days(Sql::run($pdo, "with z(s, e, o) as (values $values)
                    select date({$zs->ms} / 1000 + z.o, 'unixepoch') as d, {$zs->tokens} as t, {$zs->n} as n
                      from {$zs->from} join z on {$zs->ms} >= z.s and {$zs->ms} < z.e
                     where $zc group by d order by d", $zargs));
            // The same day series by token kind (same days, same order as daily).
            foreach (Sql::run($pdo, "with z(s, e, o) as (values $values)
                    select date({$zs->ms} / 1000 + z.o, 'unixepoch') as d, {$zs->col('input')} as i,
                           {$zs->col('output')} as o, {$zs->col('cache_create')} as cc, {$zs->col('cache_read')} as cr
                      from {$zs->from} join z on {$zs->ms} >= z.s and {$zs->ms} < z.e
                     where $zc group by d order by d", $zargs) as $k) {
                $res['daily_kinds'][] = [
                    'date' => (string) $k['d'], 'input' => (int) $k['i'], 'output' => (int) $k['o'],
                    'cache_create' => (int) $k['cc'], 'cache_read' => (int) $k['cr'],
                ];
            }

            // Token kinds per hour of the viewer (0–23, all days of the time range together): "Tokens per hour",
            // when only one day is chosen.
            foreach (Sql::run($pdo, "with z(s, e, o) as (values $values)
                    select cast(strftime('%H', {$zs->ms} / 1000 + z.o, 'unixepoch') as integer) as h, {$zs->col('input')} as i,
                           {$zs->col('output')} as o, {$zs->col('cache_create')} as cc, {$zs->col('cache_read')} as cr
                      from {$zs->from} join z on {$zs->ms} >= z.s and {$zs->ms} < z.e
                     where $zc group by h", $zargs) as $k) {
                $res['hourly_kinds'][(int) $k['h']] = [
                    'input' => (int) $k['i'], 'output' => (int) $k['o'], 'cache_create' => (int) $k['cc'], 'cache_read' => (int) $k['cr'],
                ];
            }

            // Breakdown per device and per Claude account in the same filter; the totals add up to the grand total.
            foreach (Sql::run($pdo, "select r.device_id as id, d.name, $tok as t, {$src->n} as n
                    from $from left join devices d on d.id = r.device_id
                   where $cond group by r.device_id, d.name order by t desc, r.device_id", $args) as $d) {
                $res['by_device'][] = ['device_id' => (int) $d['id'], 'name' => $d['name'], 'tokens' => (int) $d['t'], 'requests' => (int) $d['n']];
            }
            foreach (Sql::run($pdo, "select r.account_id as id, max(a.display_name) as dn, max(a.email) as em,
                    $tok as t, {$src->n} as n
                    from $from left join accounts a on a.user_id = r.user_id and a.account_id = r.account_id
                   where $cond group by r.account_id order by t desc, r.account_id", $args) as $a) {
                $res['by_account'][] = [
                    'account_id' => $a['id'], 'display_name' => $a['dn'], 'email' => $a['em'],
                    'tokens' => (int) $a['t'], 'requests' => (int) $a['n'],
                ];
            }

            foreach (Sql::run($pdo, "select cast(strftime('%H', {$src->localSec}, 'unixepoch') as integer) as h, {$src->n} as n
                    from $from where $cond group by h", $args) as $b) {
                $res['clock'][(int) $b['h']] = (int) $b['n'];
            }
            // %w: 0 = Sunday; week[0] is Monday.
            foreach (Sql::run($pdo, "select cast(strftime('%w', {$src->localSec}, 'unixepoch') as integer) as w, {$src->n} as n
                    from $from where $cond group by w", $args) as $b) {
                $res['week'][((int) $b['w'] + 6) % 7] = (int) $b['n'];
            }

            // The request count of the longest answer does not belong in the answer.
            $a = $src->sum
                ? Sql::run($pdo, "select date(r.max_o_ts / 1000 + r.off * 60, 'unixepoch') as d, r.max_o as o
                    from $from where $cond order by o desc, r.max_o_ts limit 1", $args)->fetch(PDO::FETCH_ASSOC)
                : Sql::run($pdo, 'select ' . self::LOCAL_DAY . " as d, coalesce(r.output, 0) as o
                    from requests r where $cond order by o desc, r.ts limit 1", $args)->fetch(PDO::FETCH_ASSOC);
            $res['longest_answer'] = ['date' => $a['d'], 'tokens' => (int) $a['o']];

            if ($src->sum) {
                [$lc, $la] = $this->labelCond($uc, $ua, $fc, $fa);
                foreach (Sql::run($pdo, "select r.label as tool, sum(r.cnt) as c from sum_labels r
                       where r.kind = 'tool' and $lc group by r.label order by c desc, r.label limit 10", $la) as $t) {
                    $res['tools'][] = ['tool' => $t['tool'], 'count' => (int) $t['c']];
                }
                $c = Sql::run($pdo, "select sum(r.n_plugin) as np, sum(r.t_plugin) as tp, sum(r.n_agent) as na, sum(r.t_agent) as ta,
                        sum(r.n_sub) as ns, sum(r.t_sub) as ts, $tok as t from $from where $cond", $args)->fetch(PDO::FETCH_ASSOC);
                $rows = [
                    ['k' => 'plugin', 'n' => $c['np'], 't' => $c['tp']], ['k' => 'agent', 'n' => $c['na'], 't' => $c['ta']],
                    ['k' => 'subagent', 'n' => $c['ns'], 't' => $c['ts']],
                    ['k' => 'main', 'n' => $n - (int) $c['np'] - (int) $c['na'] - (int) $c['ns'], 't' => (int) $c['t'] - (int) $c['tp'] - (int) $c['ta'] - (int) $c['ts']],
                ];
                // Like the grouping over the individual requests: only callers with requests.
                $res['callers'] = self::callers(array_values(array_filter($rows, static fn(array $r): bool => (int) $r['n'] > 0)));
                foreach (Sql::run($pdo, "select r.label as a, max(r.plugin) as p, sum(r.n) as n, sum(r.t) as t from sum_labels r
                       where r.kind = 'agent' and $lc group by r.label order by n desc, a limit 10", $la) as $g) {
                    $res['agents'][] = ['name' => $g['a'], 'plugin' => $g['p'], 'requests' => (int) $g['n'], 'tokens' => (int) $g['t']];
                }
                foreach (Sql::run($pdo, "select r.label as k, sum(r.n) as n from sum_labels r
                       where r.kind = 'stop' and $lc group by r.label order by n desc, k", $la) as $o) {
                    $res['stop_reasons'][] = ['reason' => $o['k'], 'requests' => (int) $o['n']];
                }
                $tn = (int) Sql::run($pdo, "select coalesce(sum(r.n_think), 0) from $from where $cond", $args)->fetchColumn();
            } else {
                foreach (Sql::run($pdo, "select t.tool, sum(t.count) as c
                        from requests r
                        join request_tools t on t.user_id = r.user_id and t.message_id = r.message_id and t.request_id = r.request_id
                       where $cond group by t.tool order by c desc, t.tool limit 10", $args) as $t) {
                    $res['tools'][] = ['tool' => $t['tool'], 'count' => (int) $t['c']];
                }
                // Who calls the model: plugin before custom agent before subagent, the rest is the main conversation.
                $res['callers'] = self::callers(Sql::run($pdo, "select case
                            when r.attribution_plugin is not null then 'plugin'
                            when r.attribution_agent is not null then 'agent'
                            when r.subagent then 'subagent' else 'main' end as k,
                        count(*) as n, sum(" . self::TOKENS . ") as t
                        from requests r where $cond group by k", $args)->fetchAll(PDO::FETCH_ASSOC));
                // Named agents (attribution_agent, otherwise the plugin), most requests first.
                foreach (Sql::run($pdo, "select coalesce(r.attribution_agent, r.attribution_plugin) as a,
                        max(r.attribution_plugin) as p, count(*) as n, sum(" . self::TOKENS . ") as t
                        from requests r where $cond and coalesce(r.attribution_agent, r.attribution_plugin) is not null
                       group by a order by n desc, a limit 10", $args) as $g) {
                    $res['agents'][] = ['name' => $g['a'], 'plugin' => $g['p'], 'requests' => (int) $g['n'], 'tokens' => (int) $g['t']];
                }
                // Outcome of the requests (stop_reason, null if not given), the most frequent first.
                foreach (Sql::run($pdo, "select r.stop_reason as k, count(*) as n
                        from requests r where $cond group by r.stop_reason order by n desc, k", $args) as $o) {
                    $res['stop_reasons'][] = ['reason' => $o['k'], 'requests' => (int) $o['n']];
                }
                $tn = (int) Sql::run($pdo, "select count(*) from requests r where $cond and r.thinking_duration_ms is not null", $args)->fetchColumn();
            }
            // Thinking time per request as points [milliseconds, thinking tokens, output tokens]; at most
            // THINKING_POINTS, spread evenly over the requests with thinking time (every k-th by time). Always from
            // the individual requests (index requests_thinking_idx).
            if ($tn > 0) {
                $k = intdiv($tn + self::THINKING_POINTS - 1, self::THINKING_POINTS);
                foreach (Sql::run($pdo, "select ms, th, o from (
                        select r.thinking_duration_ms as ms, coalesce(r.thinking, 0) as th, coalesce(r.output, 0) as o,
                               row_number() over (order by r.ts, r.message_id) as i
                          from requests r indexed by requests_thinking_idx where $rcond and r.thinking_duration_ms is not null)
                        where (i - 1) % ? = 0 order by i", array_merge($rargs, [$k])) as $pt) {
                    $res['thinking_points'][] = [(int) $pt['ms'], (int) $pt['th'], (int) $pt['o']];
                }
            }
        }

        $res['legacy'] = self::legacy($pdo, $uids, $f, $zone);
        $res['badges'] = self::badges($res);
        return $res;
    }

    /**
     * Condition on sum_labels (alias r) from the user and filter condition of the totals.
     *
     * @param list<int> $ua
     * @param list<string> $fc
     * @param list<int|string> $fa
     * @return array{0: string, 1: list<int|string>}
     */
    private function labelCond(string $uc, array $ua, array $fc, array $fa): array
    {
        return [implode(' and ', array_merge([$uc], $fc)), array_merge($ua, $fa)];
    }

    /**
     * Legacy data, only marked and only for (device, local day) without any request of this device.
     * An account filter hides it (the legacy data knows no accounts).
     *
     * @param list<int> $uids
     * @param array<string,mixed> $f
     * @return array<string,mixed>|null
     */
    public static function legacy(PDO $pdo, array $uids, array $f, DateTimeZone $zone): ?array
    {
        // The legacy data has no account: it is missing for a specific account, but belongs to "No account" (unknown_account).
        if ($f['account'] !== '') {
            return null;
        }
        [$from, $to] = self::dateRange($f, $zone);
        [$uc, $args] = self::userCond('l.user_id', $uids);
        $conds = [$uc];
        if ($f['model'] !== '') {
            $conds[] = 'l.model = ?';
            $args[] = $f['model'];
        }
        if ($f['device'] !== 0) {
            $conds[] = 'l.device_id = ?';
            $args[] = $f['device'];
        }
        if ($from !== null) {
            $conds[] = 'l.date >= ?';
            $args[] = $from;
        }
        if ($to !== null) {
            $conds[] = 'l.date < ?';
            $args[] = $to;
        }
        // The time window around the day (−2 to +3 days UTC) lets the index (user_id, ts) be used.
        $days = self::days(Sql::run($pdo, 'select l.date as d, coalesce(sum(l.tokens), 0) as t, 0 as n
              from legacy_model_days l
             where ' . implode(' and ', $conds) . " and not exists (
                   select 1 from requests r
                    where r.user_id = l.user_id and r.device_id = l.device_id
                      and r.ts >= (cast(strftime('%s', l.date) as integer) - 2 * 86400) * 1000
                      and r.ts < (cast(strftime('%s', l.date) as integer) + 3 * 86400) * 1000
                      and " . self::LOCAL_DAY . ' = l.date)
             group by l.date order by l.date', $args));
        if ($days === []) {
            return null;
        }
        $tokens = 0;
        foreach ($days as $d) {
            $tokens += $d['tokens'];
        }
        return ['days' => count($days), 'first' => $days[0]['date'], 'last' => $days[count($days) - 1]['date'], 'tokens' => $tokens, 'daily' => $days];
    }

    /**
     * from/to as local days of the time zone: from (inclusive) and to (exclusive); null = open.
     * If to reaches into a day, that day still belongs (partly) to it.
     *
     * @param array<string,mixed> $f
     * @return array{0: ?string, 1: ?string}
     */
    private static function dateRange(array $f, DateTimeZone $zone): array
    {
        $from = $f['from'] === null ? null : (new DateTimeImmutable('@' . $f['from']))->setTimezone($zone)->format('Y-m-d');
        $to = null;
        if ($f['to'] !== null) {
            $l = (new DateTimeImmutable('@' . $f['to']))->setTimezone($zone);
            $to = $l->format('Y-m-d');
            if ($l->format('His') !== '000000') {
                $to = (new DateTimeImmutable($to, new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d');
            }
        }
        return [$from, $to];
    }

    /**
     * Segments of the zone with the same offset that cover the time range [first, last] (milliseconds):
     * [from ms, to ms exclusive, offset in seconds]; the first starts open, the last ends open.
     *
     * @return list<array{int,int,int}>
     */
    public static function segments(DateTimeZone $zone, int $firstMs, int $lastMs): array
    {
        $tr = $zone->getTransitions(intdiv($firstMs, 1000) - 1, intdiv($lastMs, 1000) + 1);
        if ($tr === false || $tr === []) {
            return [[PHP_INT_MIN, PHP_INT_MAX, $zone->getOffset(new DateTimeImmutable('@' . intdiv($firstMs, 1000)))]];
        }
        $tr = array_values($tr);
        $out = [];
        foreach ($tr as $i => $t) {
            $out[] = [
                $i === 0 ? PHP_INT_MIN : $t['ts'] * 1000,
                isset($tr[$i + 1]) ? $tr[$i + 1]['ts'] * 1000 : PHP_INT_MAX,
                (int) $t['offset'],
            ];
        }
        return $out;
    }

    /**
     * First day with data across the users (YYYY-MM-DD, local time of the work like the day values), legacy data
     * included; null without data. null instead of a list means: all users. Per user the index
     * (user_id, ts) is used.
     *
     * @param list<int>|null $uids
     */
    public function firstDay(?array $uids): ?string
    {
        $pdo = $this->db->pdo();
        $uids ??= array_map('intval', $pdo->query('select id from users order by id')->fetchAll(PDO::FETCH_COLUMN));
        $first = null;
        foreach ($uids as $uid) {
            $days = [
                Sql::run($pdo, "select date(ts / 1000 + utc_offset_min * 60, 'unixepoch') from requests where user_id = ? order by ts limit 1", [$uid])->fetchColumn(),
                Sql::run($pdo, 'select min(date) from legacy_model_days where user_id = ?', [$uid])->fetchColumn(),
            ];
            foreach ($days as $d) {
                if (is_string($d) && ($first === null || $d < $first)) {
                    $first = $d;
                }
            }
        }
        return $first;
    }

    /** @param list<int> $uids */
    private function hasData(array $uids): bool
    {
        [$uc, $ua] = self::userCond('user_id', $uids);
        return (bool) Sql::run($this->db->pdo(), "select exists(select 1 from requests where $uc)
            or exists(select 1 from legacy_model_days where $uc)", array_merge($ua, $ua))->fetchColumn();
    }

    /**
     * The four fixed badges from the result.
     *
     * @param array<string,mixed> $r
     * @return list<array{id:string,value:int}>
     */
    private static function badges(array $r): array
    {
        $out = [];
        if ($r['requests'] === 0) {
            return $out;
        }
        $night = array_sum(array_slice($r['clock'], 0, 5));
        if ($night * 5 >= $r['requests']) { // >= 20 %
            $out[] = ['id' => 'night_owl', 'value' => $night];
        }
        $weekend = $r['week'][5] + $r['week'][6];
        if ($weekend * 5 >= $r['requests'] * 2) { // >= 40 %
            $out[] = ['id' => 'weekend', 'value' => $weekend];
        }
        if ($r['longest_streak'] >= 3) {
            $out[] = ['id' => 'streak', 'value' => $r['longest_streak']];
        }
        if ($r['record_day'] !== null && $r['record_day']['tokens'] >= 1_000_000_000) {
            $out[] = ['id' => 'billion_day', 'value' => $r['record_day']['tokens']];
        }
        return $out;
    }

    /**
     * Longest run of consecutive days in the list sorted by date.
     *
     * @param list<array{date:string}> $days
     */
    private static function longestStreak(array $days): int
    {
        $best = 0;
        $cur = 0;
        $prev = null;
        foreach ($days as $d) {
            $t = DateTimeImmutable::createFromFormat('!Y-m-d', $d['date'], new DateTimeZone('UTC'));
            if ($t === false) {
                continue;
            }
            $day = intdiv($t->getTimestamp(), 86400);
            $cur = $cur > 0 && $prev !== null && $day === $prev + 1 ? $cur + 1 : 1;
            $prev = $day;
            $best = max($best, $cur);
        }
        return $best;
    }

    /** @return list<array{date:string,tokens:int,requests:int}> */
    private static function days(PDOStatement $st): array
    {
        $out = [];
        foreach ($st as $row) {
            $out[] = ['date' => (string) $row['d'], 'tokens' => (int) $row['t'], 'requests' => (int) $row['n']];
        }
        return $out;
    }

    private static function ratio(int $num, int $den): ?float
    {
        return $den === 0 ? null : $num / (float) $den;
    }

    /**
     * Conditions of the filter on requests (alias r) without the user condition; values only as parameters.
     *
     * @param array<string,mixed> $f
     * @return array{0: list<string>, 1: list<int|string>}
     */
    public static function filterConds(array $f): array
    {
        $f += self::NO_FILTER;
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
            $conds[] = 'r.ts >= ?';
            $args[] = (int) $f['from'] * 1000;
        }
        if ($f['to'] !== null) {
            $conds[] = 'r.ts < ?';
            $args[] = (int) $f['to'] * 1000;
        }
        return [$conds, $args];
    }

    /**
     * @param list<int> $uids
     * @return array{0: string, 1: list<int>}
     */
    public static function userCond(string $column, array $uids): array
    {
        if ($uids === []) {
            return ['0', []];
        }
        if (count($uids) === 1) {
            return [$column . ' = ?', [(int) $uids[0]]];
        }
        return [$column . ' in (' . implode(', ', array_fill(0, count($uids), '?')) . ')', array_map('intval', $uids)];
    }
}
