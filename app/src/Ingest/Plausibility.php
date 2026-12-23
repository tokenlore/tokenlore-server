<?php

declare(strict_types=1);

namespace Tokenlore\Ingest;

use Tokenlore\Db\Database;

// Flags sessions with noticeably many requests, but rejects nothing (plausibility.go).
final class Plausibility
{
    // Default values of the settings table, in case the user is missing the row.
    private const DEFAULT_PER_SECOND = 50;
    private const DEFAULT_PER_MINUTE = 500;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Counted are all stored requests of the session (subagents carry the same session_id) per second and
     * per minute in UTC (ts in milliseconds, calendar boundaries). From flag_per_second or flag_per_minute of the user
     * (count ≥ limit) flagged is set, reason '≥50/s' or '≥500/min'; if both apply, the per-second reason wins.
     * A set flag is never removed. If the session row is still missing, it is created without device_id;
     * the row of another user stays untouched (Store passes only the user's own sessions).
     * Returned are all currently flagged sessions among the checked ones (new or already there before), sorted.
     * Runs in the caller's transaction (Store), does not open one itself.
     *
     * @param list<string> $sessionIds
     * @return list<string>
     */
    public function flag(int $uid, array $sessionIds): array
    {
        $ids = array_values(array_unique(array_map('strval', $sessionIds)));
        if ($ids === []) {
            return [];
        }
        sort($ids, SORT_STRING);
        // Passed as a JSON list (json_each): no limit on the number of placeholders.
        $json = json_encode($ids, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $pdo = $this->db->pdo();
        $st = $pdo->prepare(<<<'SQL'
            insert into sessions (user_id, session_id, flagged, flag_reason)
            select :uid, id, 1, reason from (
              select i.value as id,
                     case when coalesce((select max(c) from (select count(*) c from requests
                                          where user_id = :uid and session_id = i.value group by ts / 1000)), 0) >= cfg.ps
                            then '≥' || cfg.ps || '/s'
                          when coalesce((select max(c) from (select count(*) c from requests
                                          where user_id = :uid and session_id = i.value group by ts / 60000)), 0) >= cfg.pm
                            then '≥' || cfg.pm || '/min'
                     end as reason
                from json_each(:ids) i
                cross join (select coalesce((select flag_per_second from settings where user_id = :uid), :dps) as ps,
                                   coalesce((select flag_per_minute from settings where user_id = :uid), :dpm) as pm) cfg
            ) where reason is not null
            on conflict (session_id) do update set flagged = 1, flag_reason = excluded.flag_reason
              where sessions.user_id = excluded.user_id
            SQL);
        $st->bindValue(':uid', $uid, \PDO::PARAM_INT);
        $st->bindValue(':ids', $json);
        $st->bindValue(':dps', self::DEFAULT_PER_SECOND, \PDO::PARAM_INT);
        $st->bindValue(':dpm', self::DEFAULT_PER_MINUTE, \PDO::PARAM_INT);
        $st->execute();

        $st = $pdo->prepare(
            'select session_id from sessions where user_id = :uid and flagged = 1'
            . ' and session_id in (select value from json_each(:ids)) order by session_id',
        );
        $st->bindValue(':uid', $uid, \PDO::PARAM_INT);
        $st->bindValue(':ids', $json);
        $st->execute();
        return array_map('strval', $st->fetchAll(\PDO::FETCH_COLUMN));
    }
}
