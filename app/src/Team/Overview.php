<?php

declare(strict_types=1);

namespace Tokenlore\Team;

use Closure;
use Tokenlore\Auth\AuthError;
use Tokenlore\Db\Database;
use Tokenlore\Stats\Costs;
use Tokenlore\Stats\ParamError;
use Tokenlore\Stats\Stats;

// Numbers for the team page: the statistics of one account (user=<id>) or the sum of all accounts (user=all), for all
// with an additional breakdown per account (by_user). The admin gets it in full (GET /api/admin/team/stats, with all filters
// like GET /api/stats). Members with team overview (TeamView) get via GET /api/team/stats only what the team page
// shows (forMembers) and only with the page's parameters (checkMemberQuery): no device, account, project or
// tool names, no email addresses. The costs (costs) are the same for both and contain none of that, except the
// number of web searches. If the team page needs another key, it belongs in KEYS here.
final class Overview
{
    /** Parameters that GET /api/team/stats and GET /api/team/costs accept; any other results in 400 unknown_param. */
    public const MEMBER_PARAMS = ['user', 'range', 'from', 'to', 'tz'];
    /** Response keys for members, in this order; by_user only for user=all. */
    public const KEYS = ['range', 'requests', 'sessions', 'tokens', 'active_days', 'longest_session_sec', 'record_day', 'models',
        'daily', 'daily_kinds', 'hourly_kinds', 'headline', 'by_user'];
    /** Keys per by_user entry. */
    public const BY_USER_KEYS = ['user_id', 'username', 'input', 'output', 'cache_create', 'cache_read', 'total', 'requests',
        'sessions', 'active_days', 'longest_session_sec'];

    /** Positive ID without leading zero, at most 16 digits (fits in int); also for the IDs in paths (AdminHandlers). */
    public const ID_PATTERN = '/^[1-9][0-9]{0,15}\z/';

    private readonly Closure $clock;
    private readonly Members $members;

    /** @param callable(): int $clock Unix seconds */
    public function __construct(private readonly Database $db, callable $clock)
    {
        $this->clock = Closure::fromCallable($clock);
        $this->members = new Members($db);
    }

    /**
     * Statistics for $query (query parameters like $_GET, with user). Errors: ParamError (invalid user or a statistics
     * parameter), AuthError UNKNOWN_USER (no account with this ID).
     *
     * @param array<array-key,mixed> $query
     * @return array<string,mixed>
     */
    public function stats(array $query): array
    {
        [$uids, $all] = $this->users($query);
        $stats = new Stats($this->db, $this->clock);
        $res = $stats->forUsers($uids, $query);
        // For all accounts, additionally the per-account breakdown (leaderboards of the team page).
        if ($all) {
            $res['by_user'] = $stats->byUser($uids, $query);
        }
        return $res;
    }

    /**
     * Costs of a time range (Stats\Costs) for one account or all, for all with by_user; without the individual days of the
     * legacy data. Parameters and errors like stats().
     *
     * @param array<array-key,mixed> $query
     * @return array<string,mixed>
     */
    public function costs(array $query): array
    {
        [$uids, $all] = $this->users($query);
        return (new Costs($this->db, $this->clock))->forUsers($uids, $query, $all);
    }

    /**
     * The accounts for user=<id> or user=all.
     *
     * @param array<array-key,mixed> $query
     * @return array{0: list<int>, 1: bool} IDs and whether all are meant
     */
    private function users(array $query): array
    {
        $user = $query['user'] ?? null;
        if ($user === 'all') {
            return [$this->members->ids(), true];
        }
        if (!is_string($user) || preg_match(self::ID_PATTERN, $user) !== 1) {
            throw new ParamError('user', 'invalid_user_param');
        }
        if (!$this->members->exists((int) $user)) {
            throw AuthError::of(AuthError::UNKNOWN_USER);
        }
        return [[(int) $user], false];
    }

    /**
     * Rejects every parameter except MEMBER_PARAMS (ParamError with its name as path), so that a member cannot filter by
     * device, account or model and thus infer details about others.
     *
     * @param array<array-key,mixed> $query
     */
    public static function checkMemberQuery(array $query): void
    {
        foreach (array_keys($query) as $name) {
            if (!in_array((string) $name, self::MEMBER_PARAMS, true)) {
                throw new ParamError((string) $name, 'unknown_param');
            }
        }
    }

    /**
     * Only the team page keys (KEYS, in this order), by_user only with BY_USER_KEYS; missing keys
     * stay out.
     *
     * @param array<string,mixed> $stats result of stats()
     * @return array<string,mixed>
     */
    public static function forMembers(array $stats): array
    {
        $out = [];
        foreach (self::KEYS as $key) {
            if (array_key_exists($key, $stats)) {
                $out[$key] = $stats[$key];
            }
        }
        if (isset($out['by_user'])) {
            $keep = array_flip(self::BY_USER_KEYS);
            $out['by_user'] = array_map(static fn(array $row): array => array_intersect_key($row, $keep), $out['by_user']);
        }
        return $out;
    }
}
