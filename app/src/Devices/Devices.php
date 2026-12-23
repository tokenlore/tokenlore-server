<?php

declare(strict_types=1);

namespace Tokenlore\Devices;

use InvalidArgumentException;
use PDO;
use Tokenlore\Db\Database;
use Tokenlore\Protocol\Limits;
use Tokenlore\Protocol\Validator;
use Tokenlore\Stats\Src;
use Tokenlore\Stats\Summaries;
use Tokenlore\Util\Names;
use Tokenlore\Util\Time;

// Devices of a user: list, block, rename (devices/keys.go, rename.go, handlers/stats.DeviceTotals).
final class Devices
{
    /** @param bool $summaries false: totals per device always from the individual requests (comparison in tests) */
    public function __construct(private readonly Database $db, private readonly bool $summaries = true)
    {
    }

    /**
     * All signing keys of a device (32 raw bytes, without duplicates): first the one reported at the device key $keyHash
     * (the delivering one), then the ones at device_keys, the active one and then the newest first, blocked ones
     * included; afterwards the earlier ones from device_sign_keys, newest first. Without $keyHash the key of
     * the active device key comes first. Unknown device: empty list.
     *
     * @param string|null $keyHash hash of the delivering device key (hashKey)
     * @return list<string>
     */
    public function signKeys(int $deviceId, ?string $keyHash = null): array
    {
        return self::signKeysIn($this->db->pdo(), $deviceId, $keyHash);
    }

    /**
     * signKeys over a given connection, also inside a running transaction (pairing, merging).
     *
     * @return list<string>
     */
    public static function signKeysIn(PDO $pdo, int $deviceId, ?string $keyHash = null): array
    {
        $st = $pdo->prepare(
            'select sign_public_key from device_keys where device_id = ? and sign_public_key is not null'
            . ' order by key_hash = ? desc, revoked_at is null desc, created_at desc, rowid desc'
        );
        $st->bindValue(1, $deviceId, PDO::PARAM_INT);
        $st->bindValue(2, $keyHash, $keyHash === null ? PDO::PARAM_NULL : PDO::PARAM_LOB);
        $st->execute();
        $keys = $st->fetchAll(PDO::FETCH_COLUMN);
        $prev = $pdo->prepare('select sign_public_key from device_sign_keys where device_id = ? order by created_at desc, rowid desc');
        $prev->execute([$deviceId]);
        $keys = array_merge($keys, $prev->fetchAll(PDO::FETCH_COLUMN));
        return array_values(array_unique(array_map('strval', $keys)));
    }

    /**
     * All signing keys of the device that the device key with hash $keyHash belongs to now (after a
     * merge, therefore the remaining device), the one reported at this device key first (signKeys). Blocked
     * device keys count too; unknown hash: empty list.
     *
     * @return list<string>
     */
    public function signKeysOfKey(string $keyHash): array
    {
        $st = $this->db->pdo()->prepare('select device_id from device_keys where key_hash = ?');
        $st->bindValue(1, $keyHash, PDO::PARAM_LOB);
        $st->execute();
        $dev = $st->fetchColumn();
        $st->closeCursor();
        return $dev === false ? [] : $this->signKeys((int) $dev, $keyHash);
    }

    /**
     * Hash of a device key, as it is stored in device_keys.key_hash (SHA-256, raw). The data intake
     * checks a key with the same hash against device_keys (not blocked) and devices (not blocked).
     */
    public static function hashKey(string $key): string
    {
        return hash('sha256', $key, true);
    }

    /**
     * Last sync across all not blocked devices of the user: when and from which device
     * (for the "Synced … ago" display in the header). Without a sync both null.
     *
     * @return array{last_sync_at: ?string, device: ?string}
     */
    public function lastSync(int $uid): array
    {
        $st = $this->db->pdo()->prepare('select name, last_seen_at from devices
             where user_id = ? and revoked_at is null and last_seen_at is not null
             order by last_seen_at desc, id limit 1');
        $st->execute([$uid]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return ['last_sync_at' => null, 'device' => null];
        }
        return ['last_sync_at' => Time::isoSec((int) $row['last_seen_at']), 'device' => (string) $row['name']];
    }

    /**
     * The devices of the user plus totals over all requests, by id. Times as RFC 3339 in UTC.
     * tokens = input + output + cache build + cache read. elsewhere: what the device delivered but was already stored
     * elsewhere ({requests, legacy_days, last_at}; without hits 0, 0, null). accounts: the account IDs with requests from this
     * device, by ID; null (at the end) stands for requests without an account.
     *
     * @return list<array<string,mixed>>
     */
    public function list(int $uid): array
    {
        Src::prepare($this->db, $this->summaries);
        return $this->db->tx(fn(PDO $pdo): array => $this->listIn($pdo, $uid), false);
    }

    /** @return list<array<string,mixed>> */
    private function listIn(PDO $pdo, int $uid): array
    {
        // Totals and pairs from the totals for the analysis when they are ready (Stats\Summaries), otherwise from requests.
        $src = Src::pick($pdo, [], $this->summaries, [$uid]);
        $totals = $pdo->prepare(
            "select r.device_id, {$src->n} as n, {$src->tokens} as tokens, {$src->first} as first_ts, {$src->last} as last_ts
               from {$src->from} where r.user_id = ? group by r.device_id"
        );
        $totals->execute([$uid]);
        $byDevice = [];
        foreach ($totals as $t) {
            $byDevice[(int) $t['device_id']] = $t;
        }
        // What was already stored elsewhere for the device (Store: elsewhere_hits): requests, distinct legacy days of both
        // kinds, last first point in time. Only counts and the device's own points in time, nothing from the other user or device.
        // "cross join" keeps the order: first the devices of the user, then their hits via the primary key.
        $hits = $pdo->prepare(
            "select h.device_id,
                    sum(case when h.kind = 'request' then 1 else 0 end) as requests,
                    count(distinct case when h.kind <> 'request' then h.date end) as legacy_days,
                    max(h.first_at) as last_at
               from devices d cross join elsewhere_hits h on h.device_id = d.id
              where d.user_id = ? group by h.device_id"
        );
        $hits->execute([$uid]);
        $elsewhere = [];
        foreach ($hits as $h) {
            $elsewhere[(int) $h['device_id']] = [
                'requests' => (int) $h['requests'],
                'legacy_days' => (int) $h['legacy_days'],
                'last_at' => Time::isoMs((int) $h['last_at'] * 1000),
            ];
        }
        // Which account ran on which device: one row per pair, requests without an account last.
        $pairs = $pdo->prepare(
            "select r.device_id, r.account_id from {$src->from} where r.user_id = ?
              group by r.device_id, r.account_id order by r.device_id, r.account_id is null, r.account_id"
        );
        $pairs->execute([$uid]);
        $accounts = [];
        foreach ($pairs as $p) {
            $accounts[(int) $p['device_id']][] = $p['account_id'];
        }
        $devices = $pdo->prepare(
            'select id, name, os, arch, tz, plugin_version, last_seen_at, created_at, revoked_at is not null as revoked
               from devices where user_id = ? order by id'
        );
        $devices->execute([$uid]);
        $out = [];
        foreach ($devices as $d) {
            $t = $byDevice[(int) $d['id']] ?? null;
            $out[] = [
                'id' => (int) $d['id'],
                'name' => $d['name'],
                'os' => $d['os'],
                'arch' => $d['arch'],
                'tz' => $d['tz'],
                'plugin_version' => $d['plugin_version'],
                // "Plugin outdated" only with a reported version; without one there is nothing to compare.
                'outdated' => $d['plugin_version'] !== null && Validator::pluginOutdated((string) $d['plugin_version']),
                'last_seen_at' => $d['last_seen_at'] === null ? null : Time::isoMs((int) $d['last_seen_at'] * 1000),
                'created_at' => Time::isoMs((int) $d['created_at'] * 1000),
                'requests' => $t === null ? 0 : (int) $t['n'],
                'tokens' => $t === null ? 0 : (int) $t['tokens'],
                'first_activity' => $t === null ? null : Time::isoMs((int) $t['first_ts']),
                'last_activity' => $t === null ? null : Time::isoMs((int) $t['last_ts']),
                'revoked' => (int) $d['revoked'] === 1,
                'accounts' => $accounts[(int) $d['id']] ?? [],
                'elsewhere' => $elsewhere[(int) $d['id']] ?? ['requests' => 0, 'legacy_days' => 0, 'last_at' => null],
            ];
        }
        return $out;
    }

    /**
     * Blocks a device of the user along with its keys (reason 'revoked'); blocking again is harmless (the first
     * point in time and reason stay). Pairing again lifts the block on the device again (Pairing::redeem).
     * false: unknown device or another user's.
     */
    public function revoke(int $uid, int $deviceId, int $now): bool
    {
        return (bool) $this->db->tx(static function (PDO $pdo) use ($uid, $deviceId, $now): bool {
            $dev = $pdo->prepare('update devices set revoked_at = coalesce(revoked_at, ?) where id = ? and user_id = ?');
            $dev->execute([$now, $deviceId, $uid]);
            if ($dev->rowCount() === 0) {
                return false;
            }
            $pdo->prepare(
                "update device_keys set revoked_reason = coalesce(revoked_reason, 'revoked'), revoked_at = coalesce(revoked_at, ?)"
                . ' where device_id = ?'
            )->execute([$now, $deviceId]);
            return true;
        });
    }

    /**
     * Renames a device of the user (also a blocked one); the name is cleaned with Names::clean.
     * false: unknown device or another user's.
     *
     * @throws InvalidArgumentException for an inadmissible name
     */
    public function rename(int $uid, int $deviceId, string $name): bool
    {
        $clean = Names::clean($name) ?? throw new InvalidArgumentException('Invalid device name');
        $st = $this->db->pdo()->prepare('update devices set name = ? where id = ? and user_id = ?');
        $st->execute([$clean, $deviceId, $uid]);
        return $st->rowCount() > 0;
    }

    /** Minimum number of overlapping completed days with tokens for a merge hint. */
    public const MERGE_MIN_DAYS = 3;

    /**
     * Pairs of devices of the user that are probably the same computer: their overlapping completed
     * legacy days are all exactly equal (per model the tokens, plus messages, sessions and
     * tool calls), and at least MERGE_MIN_DAYS of them have tokens. Only a hint; the data changes only
     * with merge(). Blocked devices count too. Pairs with an entry in device_predecessors are left out: an open
     * pair is already asked about by the predecessor hint (predecessorHints), a rejected one never asks again.
     *
     * The same legacy days are stored only by the first device; another one rejects them (Store::storeLegacy) and
     * gets hits in elsewhere_hits for it with its own delivered values and its own completion.
     * Compared is therefore per device its legacy data plus these hits, as if they were stored rows; if the
     * device has the row itself by now, its row counts. Where the hit came from (which device, which user)
     * does not matter: two devices with the same values of their own have the same legacy data.

     * A day is completed for a device if it has legacy data for it and all these rows carry complete = 1;
     * overlapping means: completed for both devices. Missing values count as 0, models without tokens
     * are left out of the comparison. into is the older device (smaller id), from the newer one.
     *
     * The comparison runs entirely in SQLite so that memory in PHP does not grow with the legacy data (legacy data
     * is unlimited per device). Only language features up to SQLite 3.27 (Requirements::MIN_SQLITE): window functions exist from 3.25,
     * ORDER BY in aggregates only from 3.44 and FULL JOIN only from 3.39, so neither.
     *
     * @return list<array{from:int, into:int}> by into, then from
     */
    public function mergeCandidates(int $uid): array
    {
        $st = $this->db->pdo()->prepare(self::MERGE_CANDIDATES_SQL);
        $st->bindValue(':uid', $uid, PDO::PARAM_INT);
        $st->bindValue(':min', self::MERGE_MIN_DAYS, PDO::PARAM_INT);
        $st->execute();
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$from, $into]) {
            $out[] = ['from' => (int) $from, 'into' => (int) $into];
        }
        return $out;
    }

    /**
     * lm/la: the legacy data per device of the user plus the hits (models and activity) with their own values,
     * a hit only if the device has no stored row with the same key (primary key).
     * Hits searched via the primary key of elsewhere_hits (device_id, kind, …). "limit -1" keeps lm and la as
     * separate intermediate tables that SQLite fills once, instead of embedding them into every subquery.
     * days: per device and day, whether all rows are completed (c), number (n) and sum (tok) of the models with tokens,
     * messages (m), sessions (s), tool calls (t).
     * grp: the completed days; rep is per day the smallest device with the same header figures.
     * cls: the class of a device day is the smallest device whose day is exactly the same (header figures and per model
     * with tokens the same tokens). Equality is transitive, so two device days have the same class exactly when
     * they are equal. Comparison is first done with rep (the usual case: one comparison per device day), only on
     * deviation with the remaining devices with the same header figures. Models: if every model with tokens of e on the same
     * day at d has the same tokens and n is equal, the model sets are equal.
     * pairs/cand: pairs with at least :min equal days with tokens; overlap: of those the pairs whose overlapping
     * days are all equal.
     * "limit -1" keeps cls as its own intermediate table: without it SQLite would embed the query into the join in cand
     * and recompute the class for every pair of rows.
     */
    private const MERGE_DAYS_SQL = <<<'SQL'
        with lm as (
            select l.device_id, l.date, l.model, l.tokens, l.complete
              from legacy_model_days l join devices d on d.id = l.device_id and d.user_id = l.user_id
             where l.user_id = :uid
            union all
            select h.device_id, h.date, h.model, h.tokens, h.complete
              from devices d cross join elsewhere_hits h
             where d.user_id = :uid and h.device_id = d.id and h.kind = 'legacy_model'
               and not exists (select 1 from legacy_model_days o
                                where o.user_id = :uid and o.device_id = h.device_id and o.date = h.date and o.model = h.model)
             limit -1
        ),
        la as (
            select l.device_id, l.date, l.messages, l.sessions, l.tool_calls, l.complete
              from legacy_activity_days l join devices d on d.id = l.device_id and d.user_id = l.user_id
             where l.user_id = :uid
            union all
            select h.device_id, h.date, h.messages, h.sessions, h.tool_calls, h.complete
              from devices d cross join elsewhere_hits h
             where d.user_id = :uid and h.device_id = d.id and h.kind = 'legacy_activity'
               and not exists (select 1 from legacy_activity_days o where o.user_id = :uid and o.device_id = h.device_id and o.date = h.date)
             limit -1
        ),
        days as (
            select device_id, date, min(c) as c, sum(n) as n, sum(tok) as tok, sum(m) as m, sum(s) as s, sum(t) as t
              from (
                select device_id, date, min(complete) as c,
                       sum(case when tokens > 0 then 1 else 0 end) as n,
                       sum(case when tokens > 0 then tokens else 0 end) as tok,
                       0 as m, 0 as s, 0 as t
                  from lm
                 group by device_id, date
                union all
                select device_id, date, complete, 0, 0,
                       coalesce(messages, 0), coalesce(sessions, 0), coalesce(tool_calls, 0)
                  from la
              )
             group by device_id, date
        ),
        grp as (
            select device_id, date, n, min(device_id) over (partition by date, n, tok, m, s, t) as rep
              from days where c = 1
        ),
        cls as (
            select g.device_id, g.date, g.n,
                   case when g.device_id = g.rep or g.n = 0 or g.n = (select count(*) from lm x
                             join lm y on y.device_id = g.device_id and y.date = x.date and y.model = x.model and y.tokens = x.tokens
                            where x.device_id = g.rep and x.date = g.date and x.tokens > 0)
                        then g.rep
                        else coalesce((select min(e.device_id) from grp e
                                        where e.date = g.date and e.rep = g.rep and e.device_id > g.rep and e.device_id < g.device_id
                                          and g.n = (select count(*) from lm x
                             join lm y on y.device_id = g.device_id and y.date = x.date and y.model = x.model and y.tokens = x.tokens
                            where x.device_id = e.device_id and x.date = g.date and x.tokens > 0)), g.device_id)
                   end as cls
              from grp g
             limit -1
        ),
        SQL;

    /** Pairs with equal days (MERGE_DAYS_SQL); pairs with an entry in device_predecessors are left out. */
    private const MERGE_CANDIDATES_SQL = self::MERGE_DAYS_SQL . <<<'SQL'
        cand as (
            select x.device_id as a, y.device_id as b, count(*) as k
              from cls x join cls y on y.date = x.date and y.cls = x.cls and y.device_id > x.device_id
             group by x.device_id, y.device_id
            having sum(case when x.n > 0 then 1 else 0 end) >= :min
        )
        select c.b, c.a
          from cand c
          join grp x on x.device_id = c.a
          join grp y on y.device_id = c.b and y.date = x.date
         where not exists (select 1 from device_predecessors p
                            where (p.device_id = c.b and p.predecessor_id = c.a) or (p.device_id = c.a and p.predecessor_id = c.b))
         group by c.a, c.b, c.k
        having count(*) = c.k
         order by c.a, c.b
        SQL;

    /**
     * Number of equal completed days with tokens per open predecessor pair, on the same basis as
     * mergeCandidates (MERGE_DAYS_SQL), but without a minimum number and without the condition that all overlapping days
     * are equal. a is the smaller device.
     */
    private const OVERLAP_SQL = self::MERGE_DAYS_SQL . <<<'SQL'
        open as (
            select device_id as b, predecessor_id as a from device_predecessors where user_id = :uid and state = 'open'
        )
        select x.device_id, y.device_id, count(*)
          from cls x join cls y on y.date = x.date and y.cls = x.cls and y.device_id > x.device_id
         where x.n > 0
           and exists (select 1 from open o where (o.a = x.device_id and o.b = y.device_id) or (o.b = x.device_id and o.a = y.device_id))
         group by x.device_id, y.device_id
        SQL;

    /**
     * Open predecessor pairs of the user as a question for the website (protocol/doc.md, "Predecessor", answer later),
     * at most one per new device B (the oldest open one; after a merge B can have several, the
     * answer then applies to this one, the next follows afterwards). predecessor: details about A as when pairing
     * (Pairing::predecessorInfo, with the signing keys of B; sign_key_match also applies if B reported a
     * key of A when pairing), recommended as when pairing (Pairing::recommendation), overlap_days: equal
     * completed days with tokens from A and B, only as information.
     *
     * @return list<array{device_id:int, predecessor:array<string,mixed>, recommended:string, overlap_days:int}> by device_id
     */
    public function predecessorHints(int $uid, int $now): array
    {
        $pdo = $this->db->pdo();
        $open = self::openPairs($pdo, $uid, null);
        if ($open === []) {
            return [];
        }
        $st = $pdo->prepare(self::OVERLAP_SQL);
        $st->bindValue(':uid', $uid, PDO::PARAM_INT);
        $st->execute();
        $overlap = [];
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$x, $y, $k]) {
            $overlap[$x . ':' . $y] = (int) $k;
        }
        $out = [];
        foreach ($open as $p) {
            [$b, $a] = [$p['device_id'], $p['predecessor_id']];
            $info = Pairing::predecessorInfo($pdo, $a, $now, self::signKeysIn($pdo, $b));
            $info['sign_key_match'] = $info['sign_key_match'] || $p['sign_key_match'];
            $out[] = [
                'device_id' => $b,
                'predecessor' => $info,
                'recommended' => Pairing::recommendation($info),
                'overlap_days' => $overlap[min($a, $b) . ':' . max($a, $b)] ?? 0,
            ];
        }
        return $out;
    }

    /**
     * Answer on the website for the open pair of device $deviceId (B, as in predecessorHints), in one
     * transaction. 'same': first block all active device keys of A (reason 'repaired', like re-pairing when
     * pairing), then merge B into A (merge; the keys of B stay active, the pair is deleted). 'new': the
     * pair is rejected (never ask again, and do not suggest merging either).
     *
     * @param 'same'|'new' $answer
     * @return int|null device A; null without an open pair for $deviceId at the user (unknown, another user's, answered)
     */
    public function answerPredecessor(int $uid, int $deviceId, string $answer, int $now): ?int
    {
        return $this->db->tx(static function (PDO $pdo) use ($uid, $deviceId, $answer, $now): ?int {
            $pair = self::openPairs($pdo, $uid, $deviceId)[0] ?? null;
            if ($pair === null) {
                return null;
            }
            $a = $pair['predecessor_id'];
            if ($answer === 'new') {
                $pdo->prepare("update device_predecessors set state = 'rejected' where device_id = ? and predecessor_id = ?")
                    ->execute([$deviceId, $a]);
                return $a;
            }
            $pdo->prepare("update device_keys set revoked_at = ?, revoked_reason = 'repaired' where device_id = ? and revoked_at is null")
                ->execute([$now, $a]);
            if (!self::mergeIn($pdo, $uid, $a, $deviceId)) {
                throw new \LogicException('Predecessor pair without both of the user\'s devices');
            }
            return $a;
        });
    }

    /**
     * Open pairs of the user, per device B the oldest (created_at, then A); with $deviceId only the one from B. Both
     * devices belong to the user (device_predecessors.user_id, deleting cleans up the pairs too).
     *
     * @return list<array{device_id:int, predecessor_id:int, sign_key_match:bool}> by device_id
     */
    private static function openPairs(PDO $pdo, int $uid, ?int $deviceId): array
    {
        $st = $pdo->prepare(
            "select p.device_id, p.predecessor_id, p.sign_key_match from device_predecessors p
               join devices b on b.id = p.device_id and b.user_id = p.user_id
               join devices a on a.id = p.predecessor_id and a.user_id = p.user_id
              where p.user_id = ? and p.state = 'open' and (? is null or p.device_id = ?)
              order by p.device_id, p.created_at, p.predecessor_id"
        );
        $st->execute([$uid, $deviceId, $deviceId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$b, $a, $match]) {
            if (isset($out[(int) $b])) {
                continue;
            }
            $out[(int) $b] = ['device_id' => (int) $b, 'predecessor_id' => (int) $a, 'sign_key_match' => (int) $match === 1];
        }
        return array_values($out);
    }

    /**
     * Merges device $from into device $into, both from the user, in one transaction: requests, error lines and sessions go
     * to $into; from the history, per day the row with the larger sum of tokens is kept as a whole (on
     * a tie the one from $into), along with the models and activity of the day; the "already elsewhere"
     * hits (elsewhere_hits) go to $into, an equal key stays one row (per field the maximum, the earlier
     * first point in time), and legacy hits whose day $into itself carries with the same values afterwards are deleted;
     * keys (active ones stay active), earlier signing keys (device_sign_keys), identifiers and predecessor pairs (movePredecessorPairs) go to $into,
     * so that the plugin of $from delivers to $into without re-pairing; afterwards capSignKeys holds the limit, and only the
     * most recently reported current signing key is safe (the others count as earlier); open pairing codes for $from and its delivery lock are deleted; $from is
     * deleted. If $into has an active key afterwards, its block is lifted, otherwise it stays.
     *
     * Requests, error lines and sessions are unique across all users (without user and device in the key); the same request
     * of two devices is therefore already one row when delivering, and the moving creates no conflict.
     *
     * false: $from same as $into, unknown device or another user's; then nothing changes.
     */
    public function merge(int $uid, int $into, int $from): bool
    {
        if ($into === $from) {
            return false;
        }
        return (bool) $this->db->tx(static fn(PDO $pdo): bool => self::mergeIn($pdo, $uid, $into, $from));
    }

    /** merge over a given connection inside a running transaction ($into and $from different). */
    private static function mergeIn(PDO $pdo, int $uid, int $into, int $from): bool
    {
        $own = $pdo->prepare('select count(*) from devices where user_id = ? and id in (?, ?)');
        $own->execute([$uid, $into, $from]);
        if ((int) $own->fetchColumn() !== 2) {
            return false;
        }
        $run = static function (string $sql, array $args) use ($pdo): void {
            $pdo->prepare($sql)->execute($args);
        };
        $run('update requests set device_id = ? where user_id = ? and device_id = ?', [$into, $uid, $from]);
        Summaries::moveDevice($pdo, $uid, $into, $from);
        $run('update request_errors set device_id = ? where user_id = ? and device_id = ?', [$into, $uid, $from]);
        $run('update sessions set device_id = ? where user_id = ? and device_id = ?', [$into, $uid, $from]);
        // History: values and signature always belong to exactly one row. If both devices have the same day,
        // the day of the device with the larger sum of tokens stays as a whole (row, models, activity), on
        // a tie the one from $into; the other is deleted. Afterwards the days from $from go to $into.
        $sums = $pdo->prepare(
            'select date, sum(tokens) from (select date, coalesce(tokens, 0) as tokens from legacy_model_days where user_id = :uid and device_id = :dev'
            . ' union all select date, 0 from legacy_activity_days where user_id = :uid and device_id = :dev'
            . ' union all select date, 0 from legacy_day_lines where user_id = :uid and device_id = :dev) group by date',
        );
        $daySums = [];
        foreach ([$into, $from] as $dev) {
            $sums->execute([':uid' => $uid, ':dev' => $dev]);
            $daySums[$dev] = $sums->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        foreach ($daySums[$from] as $date => $sum) {
            if (!isset($daySums[$into][$date])) {
                continue;
            }
            $loser = (int) $sum > (int) $daySums[$into][$date] ? $into : $from;
            foreach (['legacy_day_lines', 'legacy_model_days', 'legacy_activity_days'] as $t) {
                $run("delete from $t where user_id = ? and device_id = ? and date = ?", [$uid, $loser, (string) $date]);
            }
        }
        foreach (['legacy_day_lines', 'legacy_model_days', 'legacy_activity_days'] as $t) {
            $run("update $t set device_id = ? where user_id = ? and device_id = ?", [$into, $uid, $from]);
        }
        // Hits "already elsewhere" like Store::storeHits: same key once, per field the maximum (NULL does not replace
        // a value), complete the maximum, first_at the earlier point in time.
        $set = [];
        foreach (['tokens', 'messages', 'sessions', 'tool_calls'] as $f) {
            $set[] = " $f = max(coalesce(elsewhere_hits.$f, excluded.$f), coalesce(excluded.$f, elsewhere_hits.$f))";
        }
        $run(
            'insert into elsewhere_hits (device_id, kind, date, model, message_id, request_id, tokens, messages, sessions, tool_calls, complete, first_at)'
            . ' select ?, kind, date, model, message_id, request_id, tokens, messages, sessions, tool_calls, complete, first_at'
            . ' from elsewhere_hits where device_id = ? and true'
            . ' on conflict (device_id, kind, date, model, message_id, request_id) do update set' . implode(',', $set) . ','
            . ' complete = max(elsewhere_hits.complete, excluded.complete),'
            . ' first_at = min(elsewhere_hits.first_at, excluded.first_at)',
            [$into, $from],
        );
        $run('delete from elsewhere_hits where device_id = ?', [$from]);
        // Hits that pointed to only one of the two devices are deleted: $into now carries the day itself with
        // exactly the values of the hit (compared with "is", NULL equal to NULL). Requests only concern other
        // users and stay.
        $run(
            "delete from elsewhere_hits where device_id = ? and kind = 'legacy_model' and exists ("
            . ' select 1 from legacy_model_days m where m.user_id = ? and m.device_id = elsewhere_hits.device_id'
            . ' and m.date = elsewhere_hits.date and m.model = elsewhere_hits.model and m.tokens is elsewhere_hits.tokens)',
            [$into, $uid],
        );
        $run(
            "delete from elsewhere_hits where device_id = ? and kind = 'legacy_activity' and exists ("
            . ' select 1 from legacy_activity_days d where d.user_id = ? and d.device_id = elsewhere_hits.device_id'
            . ' and d.date = elsewhere_hits.date and d.messages is elsewhere_hits.messages'
            . ' and d.sessions is elsewhere_hits.sessions and d.tool_calls is elsewhere_hits.tool_calls)',
            [$into, $uid],
        );
        $run('update device_keys set device_id = ? where device_id = ?', [$into, $from]);
        // Earlier signing keys come along; a key belongs to exactly one device, so there are no duplicates.
        $run('update device_sign_keys set device_id = ? where device_id = ?', [$into, $from]);
        self::capSignKeys($pdo, $into);
        $run('update device_sources set device_id = ? where user_id = ? and device_id = ?', [$into, $uid, $from]);
        self::movePredecessorPairs($pdo, $into, $from);
        // Open codes for $from are deleted; redeemed ones stay as history at $into.
        $run('delete from pair_codes where user_id = ? and device_id = ? and used_at is null', [$uid, $from]);
        $run('update pair_codes set device_id = ? where user_id = ? and device_id = ?', [$into, $uid, $from]);
        $run('delete from device_locks where device_id = ?', [$from]);
        // Last seen: the later point in time of both devices (max() ignores NULL).
        $run('update devices set last_seen_at = (select max(last_seen_at) from devices where id in (?, ?)) where id = ?', [$into, $from, $into]);
        $run('delete from devices where id = ? and user_id = ?', [$from, $uid]);
        $run(
            'update devices set revoked_at = null where id = ?'
            . ' and exists (select 1 from device_keys where device_id = ? and revoked_at is null)',
            [$into, $into],
        );
        return true;
    }

    /**
     * Predecessor pairs (device_predecessors) when merging: pairs between $into and $from are deleted (afterwards they would
     * be self-pairs); the remaining pairs from $from, as a new device and as a predecessor, then point to $into, because
     * the identifiers move there too. If $into already has the same pair, one entry stays, and rejected wins:
     * rejected means never asking again for this pair.
     */
    private static function movePredecessorPairs(PDO $pdo, int $into, int $from): void
    {
        $pdo->prepare('delete from device_predecessors where (device_id = ? and predecessor_id = ?) or (device_id = ? and predecessor_id = ?)')
            ->execute([$from, $into, $into, $from]);
        foreach (['device_id' => 'predecessor_id', 'predecessor_id' => 'device_id'] as $mine => $other) {
            $pdo->prepare(
                "update device_predecessors set state = 'rejected' where $mine = ? and state = 'open' and exists ("
                . "select 1 from device_predecessors o where o.$mine = ? and o.$other = device_predecessors.$other and o.state = 'rejected')"
            )->execute([$into, $from]);
            $pdo->prepare("update or ignore device_predecessors set $mine = ? where $mine = ?")->execute([$into, $from]);
        }
        // Only pairs remain that $into already had; they are deleted with $from.
        $pdo->prepare('delete from device_predecessors where device_id = ? or predecessor_id = ?')->execute([$from, $from]);
    }

    /**
     * Holds the device at Limits::MAX_SIGN_KEYS_PER_DEVICE (after pairing and merging). The most recently reported
     * current key (at the newest active device key with a signing key) always stays. All others count
     * as earlier, also the ones at other active device keys after a merge (decision Z8 a); from them
     * the most recently reported ones stay, until the limit is reached. The oldest are dropped: deleted from device_sign_keys
     * and cleared at device keys. The server no longer accepts rows with a key removed this way from this device;
     * stored rows stay.
     */
    public static function capSignKeys(PDO $pdo, int $deviceId): void
    {
        $cur = $pdo->prepare(
            'select sign_public_key from device_keys where device_id = ? and revoked_at is null and sign_public_key is not null'
            . ' order by created_at desc, rowid desc limit 1'
        );
        $cur->execute([$deviceId]);
        $current = $cur->fetchColumn();
        $cur->closeCursor();
        $keep = $current === false ? [] : [(string) $current => true];
        // Same age: the key at the device key is the newer one (it replaced the earlier ones at the same pairing),
        // in device_sign_keys the one sent last (the plugin sends the oldest first).
        $prev = $pdo->prepare(
            'select sign_public_key from ('
            . ' select sign_public_key, created_at, 1 as at_key, rowid as r from device_keys'
            . '  where device_id = :dev and sign_public_key is not null'
            . ' union all select sign_public_key, created_at, 0, rowid from device_sign_keys where device_id = :dev'
            . ') order by created_at desc, at_key desc, r desc'
        );
        $prev->execute([':dev' => $deviceId]);
        $drop = [];
        foreach ($prev->fetchAll(PDO::FETCH_COLUMN) as $key) {
            $key = (string) $key;
            if (isset($keep[$key]) || isset($drop[$key])) {
                continue;
            }
            if (count($keep) < Limits::MAX_SIGN_KEYS_PER_DEVICE) {
                $keep[$key] = true;
            } else {
                $drop[$key] = true;
            }
        }
        $del = $pdo->prepare('delete from device_sign_keys where device_id = ? and sign_public_key = ?');
        $clear = $pdo->prepare('update device_keys set sign_public_key = null where device_id = ? and sign_public_key = ?');
        foreach (array_keys($drop) as $key) {
            foreach ([$del, $clear] as $st) {
                $st->bindValue(1, $deviceId, PDO::PARAM_INT);
                $st->bindValue(2, (string) $key, PDO::PARAM_LOB);
                $st->execute();
            }
        }
    }
}
