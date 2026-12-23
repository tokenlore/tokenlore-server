<?php

declare(strict_types=1);

namespace Tokenlore\Ingest;

use PDO;
use PDOStatement;
use Tokenlore\Db\Database;
use Tokenlore\Protocol\Validator;
use Tokenlore\Stats\Summaries;
use Tokenlore\Util\GoJson;

// Stores a checked batch in a transaction. Every writing statement is bound to the delivering user
// (user_id from the device key, elsewhere_hits via their device); only the checks for data of other users and for identical
// history read across all users.
// Requests, error lines and history days come as signed lines (z, s); per line z and s are stored
// unchanged along with the values read from them. A stored line is never replaced: if it comes again, the first one stays with its
// signature, a maximum over two lines would not have a signature (section "Repeated delivery").
// Every request and every session lies exactly once on the server, across all users: whoever delivers first owns
// it. The Store treats an error line (requests with kind error, table request_errors) like a request of the same
// session: its own key among the error lines, otherwise the same rules, and it counts as a request in the response. What belongs to another user is skipped and only counted (elsewhere_hits); likewise history days,
// that another device already has with exactly the same models and tokens.
final class Store
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Stores the batch (result of Decoder::validate) and sets device data and last_seen_at. One BEGIN IMMEDIATE
     * per batch; on error none of it remains.
     * Response: delivered counts, the requests this user already had (known_requests), the flagged
     * sessions of the batch, the number of requests that already belong to another user (or lie in that user's
     * session), and the rejected history days; without numbers, users or devices of the other.
     *
     * @param array<string, mixed> $batch
     * @return array{requests:int, legacy_days:int, sessions:int, accounts:int, known_requests:int,
     *               flagged_sessions:list<string>, elsewhere_requests:int, legacy_rejected_days:list<string>}
     * @param string|null $keyHash hash of the delivering key (Devices::hashKey): only this key is valid, not
     *        any key of the device; that way a key that was blocked by re-pairing during the delivery
     *        fails, even though the device has a new one. null: any valid key of the device suffices.
     * @throws DeviceRevoked if device, key or account are blocked in the meantime, or the device does not belong to the user
     */
    public function save(int $uid, int $deviceId, array $batch, int $nowMs, ?string $keyHash = null): array
    {
        $pdo = $this->db->pdo();
        // Its own transaction instead of Database::tx: the rollback thus does not rely on PDO::inTransaction(), which does not
        // recognize a BEGIN started via exec under PHP 8.2.
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $res = $this->write($pdo, $uid, $deviceId, $batch, intdiv($nowMs, 1000), $keyHash);
            $pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (\Throwable) {
                // The original exception is the more important one.
            }
            throw $e;
        }
        return [
            'requests' => count($batch['requests']),
            'legacy_days' => count($batch['legacy_days']),
            'sessions' => count($batch['sessions']),
            'accounts' => count($batch['accounts']),
        ] + $res;
    }

    /**
     * @param array<string, mixed> $b
     * @return array{known_requests:int, flagged_sessions:list<string>, elsewhere_requests:int, legacy_rejected_days:list<string>}
     */
    private function write(PDO $pdo, int $uid, int $dev, array $b, int $now, ?string $keyHash): array
    {
        $d = $b['device'];
        $st = $pdo->prepare(
            'update devices set os = ?, arch = ?, tz = ?, plugin_version = ?, last_seen_at = ?'
            . ' where id = ? and user_id = ? and revoked_at is null'
            . ' and exists (select 1 from device_keys k where k.device_id = devices.id and k.revoked_at is null'
            . ($keyHash === null ? '' : ' and k.key_hash = cast(? as blob)') . ')'
            . ' and exists (select 1 from users u where u.id = devices.user_id and u.disabled_at is null)',
        );
        $args = [$d['os'], $d['arch'], $d['tz'], $d['plugin_version'], $now, $dev, $uid];
        if ($keyHash !== null) {
            $args[] = $keyHash;
        }
        self::run($st, $args);
        if ($st->rowCount() !== 1) {
            throw new DeviceRevoked();
        }

        // Table => rows per key; requests and error lines are each unique on their own.
        $rows = [];
        foreach (['requests' => 'request', 'request_errors' => 'error'] as $table => $kind) {
            $rows[$table] = self::firstPerKey(array_filter($b['requests'], static fn(array $r): bool => $r['kind'] === $kind));
        }
        $ids = [];
        foreach (array_merge(array_values($rows['requests']), array_values($rows['request_errors']), $b['sessions']) as $r) {
            $ids[$r['session_id']] = true;
        }
        $foreignSessions = $this->foreignSessions($pdo, $uid, array_keys($ids));
        $foreign = [];
        $own = [];
        foreach ($rows as $table => $in) {
            $foreign[$table] = $this->foreignRequests($pdo, $uid, $table, $in, $foreignSessions);
            $own[$table] = array_diff_key($in, $foreign[$table]);
        }

        $this->storeSessions($pdo, $uid, $dev, array_values(array_filter(
            $b['sessions'],
            static fn(array $s): bool => !isset($foreignSessions[$s['session_id']]),
        )));
        $this->claimSessions($pdo, $uid, $dev, array_merge(array_values($own['requests']), array_values($own['request_errors'])));
        $known = $this->storeRequests($pdo, $uid, $dev, $own['requests']) + $this->storeErrors($pdo, $uid, $dev, $own['request_errors']);
        $this->storeAccounts($pdo, $uid, $b['accounts'], $now);
        [$rejected, $hits] = $this->storeLegacy($pdo, $uid, $dev, $b['legacy_days'], $now);
        // Skipped error lines count like requests (kind request).
        foreach ($foreign as $table => $keys) {
            foreach (array_keys($keys) as $k) {
                $hits[] = ['kind' => 'request', 'message_id' => $rows[$table][$k]['message_id'], 'request_id' => $rows[$table][$k]['request_id']];
            }
        }
        $this->storeHits($pdo, $dev, $hits, $now);
        // Catch up the totals for the analysis in the same write (only if they are done, otherwise advance computes them).
        Summaries::afterInsert($pdo);

        $ownSessions = array_values(array_filter(array_map('strval', array_keys($ids)), static fn(string $id): bool => !isset($foreignSessions[$id])));
        return [
            'known_requests' => $known,
            'flagged_sessions' => (new Plausibility($this->db))->flag($uid, $ownSessions),
            'elsewhere_requests' => count($foreign['requests']) + count($foreign['request_errors']),
            'legacy_rejected_days' => $rejected,
        ];
    }

    /**
     * Sessions among $ids that belong to another user: their row in sessions or a stored request
     * in it belongs to them. Passed as a JSON list (json_each): no limit on the number of placeholders.
     *
     * @param list<int|string> $ids
     * @return array<string, true>
     */
    private function foreignSessions(PDO $pdo, int $uid, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $json = json_encode(array_map('strval', $ids), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $st = $pdo->prepare(
            'select s.session_id from sessions s where s.session_id in (select value from json_each(:ids)) and s.user_id <> :uid'
            . ' union select r.session_id from requests r where r.session_id in (select value from json_each(:ids)) and r.user_id <> :uid',
        );
        self::run($st, [':ids' => $json, ':uid' => $uid]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $out[(string) $id] = true;
        }
        return $out;
    }

    /**
     * Requests (or error lines, depending on $table) that already belong to another user or lie in another user's
     * session.
     *
     * @param 'requests'|'request_errors' $table
     * @param array<string, array<string, mixed>> $requests from firstPerKey
     * @param array<string, true> $foreignSessions
     * @return array<string, true> keys as in $requests
     */
    private function foreignRequests(PDO $pdo, int $uid, string $table, array $requests, array $foreignSessions): array
    {
        $out = [];
        $keys = [];
        foreach ($requests as $k => $r) {
            if (isset($foreignSessions[$r['session_id']])) {
                $out[$k] = true;
            } else {
                $keys[] = [$r['message_id'], $r['request_id']];
            }
        }
        if ($keys !== []) {
            $st = $pdo->prepare(
                'select r.message_id, r.request_id from json_each(:keys) j'
                . " join $table r on r.message_id = json_extract(j.value, '$[0]') and r.request_id = json_extract(j.value, '$[1]')"
                . ' where r.user_id <> :uid',
            );
            self::run($st, [':keys' => json_encode($keys, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ':uid' => $uid]);
            foreach ($st->fetchAll(PDO::FETCH_NUM) as [$m, $r]) {
                $out[$m . "\0" . $r] = true;
            }
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    /**
     * Counts skipped items per device in elsewhere_hits. A repeated hit leaves first_at as it is; the device's own values
     * of rejected days are merged per field by maximum as in storeLegacy (NULL does not replace a value), complete stays 1.
     *
     * @param list<array<string, mixed>> $hits per hit kind and the parts of the key, for legacy data the values
     */
    private function storeHits(PDO $pdo, int $dev, array $hits, int $now): void
    {
        if ($hits === []) {
            return;
        }
        $set = [];
        foreach (['tokens', 'messages', 'sessions', 'tool_calls'] as $f) {
            $set[] = " $f = max(coalesce(elsewhere_hits.$f, excluded.$f), coalesce(excluded.$f, elsewhere_hits.$f))";
        }
        $st = $pdo->prepare(
            'insert into elsewhere_hits (device_id, kind, date, model, message_id, request_id, tokens, messages, sessions, tool_calls, complete, first_at)'
            . ' values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            . ' on conflict (device_id, kind, date, model, message_id, request_id) do update set' . implode(',', $set) . ','
            . ' complete = max(elsewhere_hits.complete, excluded.complete)',
        );
        foreach ($hits as $h) {
            self::run($st, [
                $dev, $h['kind'], $h['date'] ?? '', $h['model'] ?? '', $h['message_id'] ?? '', $h['request_id'] ?? '',
                $h['tokens'] ?? null, $h['messages'] ?? null, $h['sessions'] ?? null, $h['tool_calls'] ?? null,
                $h['complete'] ?? 0, $now,
            ]);
        }
    }

    // All lists are written sorted (as in the Go server; there to avoid deadlocks).

    /** @param list<array<string, mixed>> $in */
    private function storeAccounts(PDO $pdo, int $uid, array $in, int $now): void
    {
        $m = [];
        foreach ($in as $a) {
            // For a duplicate identifier the last entry wins; a missing address deletes nothing.
            $id = "\0" . $a['account_id'];
            if (isset($m[$id]) && $a['email'] === '' && $a['email_mode'] !== 'off') {
                $a['email'] = $m[$id]['email'];
            }
            $m[$id] = $a;
        }
        ksort($m, SORT_STRING);
        // An account belongs to the user only if they have a request or session of their own with it (stored, also from
        // this batch, which was written before); otherwise it is left out. Whoever only delivers another user's requests
        // thus does not get that user's account into their list.
        $known = $pdo->prepare(
            'select exists (select 1 from accounts where user_id = :uid and account_id = :id)'
            . ' or exists (select 1 from requests where user_id = :uid and account_id = :id)'
            . ' or exists (select 1 from sessions where user_id = :uid and account_id = :id)',
        );
        // New accounts: off or a missing address yields NULL. Known ones: off deletes the address,
        // short/full without an address leaves it unchanged.
        $st = $pdo->prepare(
            'insert into accounts (user_id, account_id, email, first_seen_at)'
            . " values (:uid, :id, case when :mode = 'off' then null else nullif(:email, '') end, :now)"
            . ' on conflict (user_id, account_id) do update set'
            . " email = case when :mode = 'off' then null when :email <> '' then :email else accounts.email end",
        );
        foreach ($m as $a) {
            self::run($known, [':uid' => $uid, ':id' => $a['account_id']]);
            if ((int) $known->fetchColumn() !== 1) {
                continue;
            }
            self::run($st, [':uid' => $uid, ':id' => $a['account_id'], ':mode' => $a['email_mode'], ':email' => $a['email'], ':now' => $now]);
        }
    }

    /** @param list<array<string, mixed>> $in */
    private function storeSessions(PDO $pdo, int $uid, int $dev, array $in): void
    {
        $m = [];
        foreach ($in as $s) {
            $id = "\0" . $s['session_id'];
            if (isset($m[$id])) {
                foreach (['cc_version', 'account_id'] as $f) {
                    if ($s[$f] === '') {
                        $s[$f] = $m[$id][$f];
                    }
                }
            }
            $m[$id] = $s;
        }
        ksort($m, SORT_STRING);
        // device_id stays if set, and is only filled if the plausibility check created the row without a device;
        // non-empty values replace old ones. Sessions of other users are already filtered out; the condition in the UPDATE
        // still protects the row of another user.
        $st = $pdo->prepare(
            'insert into sessions (user_id, session_id, device_id, cc_version, account_id)'
            . " values (?, ?, ?, nullif(?, ''), nullif(?, ''))"
            . ' on conflict (session_id) do update set'
            . ' device_id = coalesce(sessions.device_id, excluded.device_id),'
            . ' cc_version = coalesce(excluded.cc_version, sessions.cc_version),'
            . ' account_id = coalesce(excluded.account_id, sessions.account_id)'
            . ' where sessions.user_id = excluded.user_id',
        );
        foreach ($m as $s) {
            self::run($st, [$uid, $s['session_id'], $dev, $s['cc_version'], $s['account_id']]);
        }
    }

    private const NUMBERS = ['input', 'output', 'cache_create', 'cache_read', 'cache_1h', 'cache_5m', 'thinking', 'web_search', 'web_fetch'];

    /**
     * Per key (message_id, request_id) the first request of the batch; later ones with the same key are dropped,
     * like a repetition across two deliveries.
     *
     * @param list<array<string, mixed>> $in
     * @return array<string, array<string, mixed>> sorted by (message_id, request_id)
     */
    private static function firstPerKey(array $in): array
    {
        $out = [];
        foreach ($in as $r) {
            // \0 does not occur in identifiers: sorted like first message_id, then request_id.
            $out[$r['message_id'] . "\0" . $r['request_id']] ??= $r;
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    /**
     * Ownership of a session is always in sessions: if the row is missing, the user's first own request or
     * error line creates it. Sorted by session_id.
     *
     * @param list<array<string, mixed>> $in the user's own requests and error lines
     */
    private function claimSessions(PDO $pdo, int $uid, int $dev, array $in): void
    {
        $ids = [];
        foreach ($in as $r) {
            $ids["\0" . $r['session_id']] = $r['session_id'];
        }
        ksort($ids, SORT_STRING);
        $sess = $pdo->prepare(
            'insert into sessions (user_id, session_id, device_id) values (?, ?, ?)'
            . ' on conflict (session_id) do update set device_id = coalesce(sessions.device_id, excluded.device_id)'
            . ' where sessions.user_id = excluded.user_id',
        );
        foreach ($ids as $id) {
            self::run($sess, [$uid, $id, $dev]);
        }
    }

    /**
     * Stores new requests along with z and s; one already stored stays unchanged, with its tools.
     *
     * @param array<string, array<string, mixed>> $in from firstPerKey, without other users' requests
     * @return int number of requests that were already stored (known_requests)
     */
    private function storeRequests(PDO $pdo, int $uid, int $dev, array $in): int
    {
        if ($in === []) {
            return 0;
        }
        $req = $pdo->prepare(
            'insert into requests (user_id, message_id, request_id, session_id, device_id, ts, utc_offset_min, model,'
            . ' input, output, cache_create, cache_read, cache_1h, cache_5m, thinking, web_search, web_fetch,'
            . ' stop_reason, subagent, account_id, extra, ' . implode(', ', Validator::REQUEST_DETAILS) . ', z, s)'
            . " values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, nullif(?, ''), ?, nullif(?, ''), ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            . ' on conflict (message_id, request_id) do nothing',
        );
        $tool = $pdo->prepare('insert into request_tools (user_id, message_id, request_id, tool, count) values (?, ?, ?, ?, ?)');
        $known = 0;
        foreach ($in as $r) {
            $extra = null;
            if ($r['extra'] !== []) {
                // Like json.Marshal of a Go map: keys sorted, < > & escaped; keys like "0" stay in an object.
                $extra = GoJson::encode((object) $r['extra'], true);
            }
            $vals = [$uid, $r['message_id'], $r['request_id'], $r['session_id'], $dev, $r['ts_ms'], $r['utc_offset_min'], $r['model']];
            foreach (self::NUMBERS as $f) {
                $vals[] = $r[$f];
            }
            array_push($vals, $r['stop_reason'], $r['subagent'] ? 1 : 0, $r['account_id'], $extra);
            foreach (Validator::REQUEST_DETAILS as $f) {
                $vals[] = $r[$f];
            }
            array_push($vals, $r['z'], $r['s']);
            self::run($req, $vals);
            if ($req->rowCount() !== 1) {
                // Already stored, by this user (other users' are filtered out beforehand): stays as it is.
                $known++;
                continue;
            }
            $tools = $r['tools'];
            ksort($tools, SORT_STRING);
            foreach ($tools as $t => $n) {
                self::run($tool, [$uid, $r['message_id'], $r['request_id'], (string) $t, $n]);
            }
        }
        return $known;
    }

    /**
     * Stores new error lines along with z and s; one already stored stays unchanged.
     *
     * @param array<string, array<string, mixed>> $in from firstPerKey, without other users' error lines
     * @return int number of error lines that were already stored (count in known_requests)
     */
    private function storeErrors(PDO $pdo, int $uid, int $dev, array $in): int
    {
        if ($in === []) {
            return 0;
        }
        $st = $pdo->prepare(
            'insert into request_errors (user_id, message_id, request_id, session_id, device_id, ts, utc_offset_min, subagent,'
            . ' account_id, ' . implode(', ', Validator::ERROR_VALUES) . ', z, s)'
            . " values (?, ?, ?, ?, ?, ?, ?, ?, nullif(?, ''), " . str_repeat('?, ', count(Validator::ERROR_VALUES)) . '?, ?)'
            . ' on conflict (message_id, request_id) do nothing',
        );
        $known = 0;
        foreach ($in as $e) {
            $vals = [$uid, $e['message_id'], $e['request_id'], $e['session_id'], $dev, $e['ts_ms'], $e['utc_offset_min'], $e['subagent'] ? 1 : 0, $e['account_id']];
            foreach (Validator::ERROR_VALUES as $f) {
                $vals[] = is_bool($e[$f]) ? (int) $e[$f] : $e[$f];
            }
            array_push($vals, $e['z'], $e['s']);
            self::run($st, $vals);
            if ($st->rowCount() !== 1) {
                $known++;
            }
        }
        return $known;
    }

    /**
     * Stores the history days (section "History on the server"). Per day the first line of the batch;
     * if the device already has a line for the day, that one stays as a whole and only complete can go from 0 to 1
     * (complete_before of the stored line against today). Otherwise the line goes into legacy_day_lines,
     * its models into legacy_model_days and its activity into legacy_activity_days.
     *
     * Rejecting: if the device does not yet have a line for the day and another device, of whichever user (also
     * blocked), has exactly the same models with the same tokens for the same day, it is the same history (say
     * from a copy of ~/.claude) and is not stored. A day without models or only with tokens 0 is never
     * rejected. Rejected items come back with their own values and their own completion as a hit (storeHits):
     * per model one legacy_model hit, the activity as legacy_activity.
     *
     * complete: day before complete_before of the line and before today (UTC); once 1, stays 1.
     *
     * @param list<array<string, mixed>> $days from Decoder::validate
     * @return array{0: list<string>, 1: list<array<string, mixed>>} rejected days, sorted, and the hits for them
     */
    private function storeLegacy(PDO $pdo, int $uid, int $dev, array $days, int $now): array
    {
        if ($days === []) {
            return [[], []];
        }
        $today = gmdate('Y-m-d', $now);
        $complete = static function (string $date, ?string $before) use ($today): int {
            // Both sides are YYYY-MM-DD; the text order is the time order.
            return $before !== null && $date < min($before, $today) ? 1 : 0;
        };
        $m = [];
        foreach ($days as $l) {
            $m["\0" . $l['date']] ??= $l;
        }
        ksort($m, SORT_STRING);

        $has = $pdo->prepare('select exists (select 1 from legacy_day_lines where user_id = ? and device_id = ? and date = ?)');
        // Another device has exactly the same models on the day: the same number of rows, and each one matches a model of the
        // batch (model and tokens).
        $same = $pdo->prepare(
            'select exists (select 1 from legacy_model_days o where o.date = :date and o.device_id <> :dev'
            . ' group by o.device_id having count(*) = :n and sum(exists (select 1 from json_each(:models) j'
            . ' where j.key = o.model and j.value is o.tokens)) = :n)',
        );
        // Record the completion afterwards: complete_before is in the stored line.
        $mark = [];
        foreach (['legacy_model_days', 'legacy_activity_days'] as $t) {
            $mark[] = $pdo->prepare(
                "update $t set complete = 1 where user_id = :uid and device_id = :dev and date = :date and complete = 0"
                . ' and exists (select 1 from legacy_day_lines l where l.user_id = :uid and l.device_id = :dev and l.date = :date'
                . " and l.date < min(json_extract(l.z, '$.complete_before'), :today))",
            );
        }
        $line = $pdo->prepare('insert into legacy_day_lines (user_id, device_id, date, z, s) values (?, ?, ?, ?, ?)');
        $model = $pdo->prepare('insert into legacy_model_days (user_id, device_id, date, model, tokens, complete) values (?, ?, ?, ?, ?, ?)');
        $activity = $pdo->prepare(
            'insert into legacy_activity_days (user_id, device_id, date, messages, sessions, tool_calls, complete) values (?, ?, ?, ?, ?, ?, ?)',
        );

        $rejected = [];
        $hits = [];
        foreach ($m as $l) {
            $date = $l['date'];
            $done = $complete($date, $l['complete_before']);
            self::run($has, [$uid, $dev, $date]);
            if ((int) $has->fetchColumn() === 1) {
                foreach ($mark as $st) {
                    self::run($st, [':uid' => $uid, ':dev' => $dev, ':date' => $date, ':today' => $today]);
                }
                continue;
            }
            $models = $l['models'];
            ksort($models, SORT_STRING);
            if (array_filter($models, static fn(int $t): bool => $t > 0) !== []) {
                self::run($same, [
                    ':date' => $date, ':dev' => $dev, ':n' => count($models),
                    ':models' => json_encode((object) $models, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ]);
                if ((int) $same->fetchColumn() === 1) {
                    $rejected[] = $date;
                    foreach ($models as $name => $tokens) {
                        $hits[] = ['kind' => 'legacy_model', 'date' => $date, 'model' => (string) $name, 'tokens' => $tokens, 'complete' => $done];
                    }
                    if ($l['activity'] !== null) {
                        $hits[] = ['kind' => 'legacy_activity', 'date' => $date, 'complete' => $done] + $l['activity'];
                    }
                    continue;
                }
            }
            self::run($line, [$uid, $dev, $date, $l['z'], $l['s']]);
            foreach ($models as $name => $tokens) {
                self::run($model, [$uid, $dev, $date, (string) $name, $tokens, $done]);
            }
            if ($l['activity'] !== null) {
                $a = $l['activity'];
                self::run($activity, [$uid, $dev, $date, $a['messages'], $a['sessions'], $a['tool_calls'], $done]);
            }
        }
        return [$rejected, $hits];
    }

    /** Runs the prepared statement with type-correct values (numbers as INTEGER, not as text). @param array<int|string, mixed> $vals */
    private static function run(PDOStatement $st, array $vals): void
    {
        foreach ($vals as $k => $v) {
            $st->bindValue(is_int($k) ? $k + 1 : $k, $v, match (true) {
                is_int($v) => PDO::PARAM_INT,
                $v === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            });
        }
        $st->execute();
    }
}
