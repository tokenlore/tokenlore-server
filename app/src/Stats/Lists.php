<?php

declare(strict_types=1);

namespace Tokenlore\Stats;

use PDO;
use Tokenlore\Db\Database;
use Tokenlore\Util\Sql;
use Tokenlore\Util\Time;

// Lists per user (like internal/stats/lists.go): models, accounts, totals per device.
// The fields match the JSON answers of /api/models and /api/accounts.
final class Lists
{
    /** @param bool $summaries false: always compute from the individual requests (comparison in tests) */
    public function __construct(private readonly Database $db, private readonly bool $summaries = true)
    {
    }

    /**
     * Models with requests and tokens in the filter, most tokens first.
     *
     * @param array<string,mixed> $f filter like Stats::NO_FILTER
     * @return list<array{model:string,requests:int,tokens:int,first:string,last:string}>
     */
    public function models(int $uid, array $f): array
    {
        Src::prepare($this->db, $this->summaries);
        return $this->db->tx(function (PDO $pdo) use ($uid, $f): array {
            $src = Src::pick($pdo, $f, $this->summaries, [$uid]);
            [$conds, $args] = $src->conds($f);
            $where = implode(' and ', array_merge(['r.user_id = ?'], $conds));
            $out = [];
            foreach (Sql::run($pdo, "select r.model, {$src->n} as n, {$src->tokens} as t, {$src->first} as a, {$src->last} as b
                    from {$src->from} where $where group by r.model order by t desc, r.model", array_merge([$uid], $args)) as $m) {
                $out[] = [
                    'model' => $m['model'], 'requests' => (int) $m['n'], 'tokens' => (int) $m['t'],
                    'first' => Time::isoMs((int) $m['a']), 'last' => Time::isoMs((int) $m['b']),
                ];
            }
            return $out;
        }, false);
    }

    /**
     * All accounts of the user with their requests in the filter (account filters stay out of it) and the requests
     * without an account summarized separately.
     *
     * @param array<string,mixed> $f
     * @return array{accounts: list<array<string,mixed>>, unknown: array{requests:int,sessions:int,tokens:int}}
     */
    public function accounts(int $uid, array $f): array
    {
        $f['account'] = '';
        $f['unknown_account'] = false;
        Src::prepare($this->db, $this->summaries);
        return $this->db->tx(fn(PDO $pdo): array => $this->accountsIn($pdo, $uid, $f), false);
    }

    /**
     * @param array<string,mixed> $f
     * @return array{accounts: list<array<string,mixed>>, unknown: array{requests:int,sessions:int,tokens:int}}
     */
    private function accountsIn(PDO $pdo, int $uid, array $f): array
    {
        $src = Src::pick($pdo, $f, $this->summaries, [$uid]);
        [$conds, $args] = $src->conds($f);
        // The conditions of the filter hang on the join, so accounts without requests are kept.
        $join = $conds === [] ? '' : ' and ' . implode(' and ', $conds);
        $n = $src->sum ? 'coalesce(sum(r.n), 0)' : 'count(r.message_id)';
        $accounts = [];
        foreach (Sql::run($pdo, "select a.account_id, a.display_name, a.email, $n as n,
                    coalesce({$src->tokens}, 0) as t, {$src->first} as first, {$src->last} as last
                  from accounts a
                  left join {$src->from} on r.user_id = a.user_id and r.account_id = a.account_id$join
                 where a.user_id = ?
                 group by a.account_id, a.display_name, a.email
                 order by t desc, a.account_id", array_merge($args, [$uid])) as $a) {
            $accounts[] = [
                'account_id' => $a['account_id'],
                'display_name' => $a['display_name'],
                'email' => $a['email'],
                'requests' => (int) $a['n'],
                'tokens' => (int) $a['t'],
                'first' => $a['first'] === null ? null : Time::isoMs((int) $a['first']),
                'last' => $a['last'] === null ? null : Time::isoMs((int) $a['last']),
            ];
        }
        $where = implode(' and ', array_merge(['r.user_id = ?'], $conds, ['r.account_id is null']));
        $u = Sql::run($pdo, "select coalesce({$src->n}, 0) as n, coalesce({$src->tokens}, 0) as t, count(distinct r.session_id) as s
                from {$src->from} where $where", array_merge([$uid], $args))->fetch(PDO::FETCH_ASSOC);
        // Keys alphabetically like a Go map.
        return ['accounts' => $accounts, 'unknown' => ['requests' => (int) $u['n'], 'sessions' => (int) $u['s'], 'tokens' => (int) $u['t']]];
    }

    /**
     * Per device with requests, the totals over all times (for the device list).
     *
     * @return array<int, array{requests:int,tokens:int,first:string,last:string}> device ID => totals
     */
    public function deviceTotals(int $uid): array
    {
        Src::prepare($this->db, $this->summaries);
        return $this->db->tx(function (PDO $pdo) use ($uid): array {
            $src = Src::pick($pdo, [], $this->summaries, [$uid]);
            $out = [];
            foreach (Sql::run($pdo, "select r.device_id, {$src->n} as n, {$src->tokens} as t, {$src->first} as a, {$src->last} as b
                    from {$src->from} where r.user_id = ? group by r.device_id", [$uid]) as $d) {
                $out[(int) $d['device_id']] = [
                    'requests' => (int) $d['n'], 'tokens' => (int) $d['t'],
                    'first' => Time::isoMs((int) $d['a']), 'last' => Time::isoMs((int) $d['b']),
                ];
            }
            return $out;
        }, false);
    }
}
