<?php

declare(strict_types=1);

namespace Tokenlore\Team;

use Closure;
use Tokenlore\Auth\AuthError;
use Tokenlore\Db\Database;
use Tokenlore\Stats\Costs;
use Tokenlore\Stats\ParamError;
use Tokenlore\Stats\Stats;

// Zahlen der Team-Seite: die Statistik eines Kontos (user=<id>) oder die Summe aller Konten (user=all), bei allen
// zusätzlich die Aufteilung je Konto (by_user). Der Admin bekommt sie ganz (GET /api/admin/team/stats, mit allen Filtern
// wie GET /api/stats). Mitglieder mit Team-Übersicht (TeamView) bekommen über GET /api/team/stats nur, was die Team-Seite
// zeigt (forMembers) und nur mit den Parametern der Seite (checkMemberQuery): keine Geräte-, Konto-, Projekt- oder
// Werkzeugnamen, keine Mail-Adressen. Die Kosten (costs) sind für beide gleich und enthalten nichts davon, ausgenommen die
// Zahl der Websuchen. Braucht die Team-Seite einen weiteren Schlüssel, gehört er hier in KEYS.
final class Overview
{
    /** Parameter, die GET /api/team/stats und GET /api/team/costs annehmen; jeder andere ergibt 400 unknown_param. */
    public const MEMBER_PARAMS = ['user', 'range', 'from', 'to', 'tz'];
    /** Schlüssel der Antwort für Mitglieder, in dieser Reihenfolge; by_user nur bei user=all. */
    public const KEYS = ['range', 'requests', 'sessions', 'tokens', 'active_days', 'longest_session_sec', 'record_day', 'models',
        'daily', 'daily_kinds', 'hourly_kinds', 'headline', 'by_user'];
    /** Schlüssel je Eintrag von by_user. */
    public const BY_USER_KEYS = ['user_id', 'username', 'input', 'output', 'cache_create', 'cache_read', 'total', 'requests',
        'sessions', 'active_days', 'longest_session_sec'];

    /** Positive ID ohne führende Null, höchstens 16 Stellen (passt in int); auch für die IDs in Pfaden (AdminHandlers). */
    public const ID_PATTERN = '/^[1-9][0-9]{0,15}\z/';

    private readonly Closure $clock;
    private readonly Members $members;

    /** @param callable(): int $clock Unix-Sekunden */
    public function __construct(private readonly Database $db, callable $clock)
    {
        $this->clock = Closure::fromCallable($clock);
        $this->members = new Members($db);
    }

    /**
     * Statistik nach $query (Abfrageparameter wie $_GET, mit user). Fehler: ParamError (user ungültig oder ein Parameter
     * der Statistik), AuthError UNKNOWN_USER (kein Konto mit dieser ID).
     *
     * @param array<array-key,mixed> $query
     * @return array<string,mixed>
     */
    public function stats(array $query): array
    {
        [$uids, $all] = $this->users($query);
        $stats = new Stats($this->db, $this->clock);
        $res = $stats->forUsers($uids, $query);
        // Bei allen Konten zusätzlich die Aufteilung je Konto (Bestenlisten der Team-Seite).
        if ($all) {
            $res['by_user'] = $stats->byUser($uids, $query);
        }
        return $res;
    }

    /**
     * Kosten eines Zeitraums (Stats\Costs) für ein Konto oder alle, bei allen mit by_user; ohne die einzelnen Tage des
     * Altbestands. Parameter und Fehler wie stats().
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
     * Die Konten zu user=<id> oder user=all.
     *
     * @param array<array-key,mixed> $query
     * @return array{0: list<int>, 1: bool} IDs und ob alle gemeint sind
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
     * Lehnt jeden Parameter außer MEMBER_PARAMS ab (ParamError mit seinem Namen als path), damit ein Mitglied nicht nach
     * Gerät, Konto oder Modell filtert und so Einzelheiten anderer erschließt.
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
     * Nur die Schlüssel der Team-Seite (KEYS, in dieser Reihenfolge), by_user nur mit BY_USER_KEYS; fehlende Schlüssel
     * bleiben weg.
     *
     * @param array<string,mixed> $stats Ergebnis von stats()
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
