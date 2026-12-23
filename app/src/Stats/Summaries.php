<?php

declare(strict_types=1);

namespace Tokenlore\Stats;

use PDO;
use Throwable;
use Tokenlore\Db\Database;
use Tokenlore\Util\Sql;

// Summen je Viertelstunde für die Auswertung (Tabellen sum_requests, sum_labels, Stand in summary_state). requests und
// request_tools bleiben die Quelle; die Summen sind ein Abzug, den recompute() für eine Folge von Viertelstunden eines
// Nutzers jederzeit vollständig aus der Quelle neu schreibt (löschen, dann gruppiert einfügen).
//
// Füllen ohne Cron und ohne Kommandozeile: advance() rechnet in Stücken von höchstens CHUNK Anfragen, jedes Stück eine
// eigene Transaktion, bis die Zeit um ist. Aufgerufen wird es vor jeder Auswertung (prepare) und nach jedem Liefern;
// bricht ein Aufruf ab, bleibt das Stück ungeschrieben und der nächste macht dort weiter. Erst neu berechnen
// (Stand version ≠ VERSION), dann nachziehen: jede Anfrage mit rowid über watermark gehört noch nicht dazu, ihre
// Viertelstunden werden neu gerechnet. Liefern zieht im selben Schreibvorgang nach (afterInsert), das Zusammenlegen
// von Geräten hängt die Summen mit um (moveDevice). Solange die Summen nicht fertig und nachgezogen sind, rechnet die
// Auswertung aus requests (usable).
//
// Neue Kennzahl: Spalte per Umstellung anlegen, in die Abfragen unten aufnehmen, VERSION erhöhen.
//
// Beträge stehen nie in den Summen, nur die Preisklasse (Prices::classSql). Ein neuer Preis gilt deshalb sofort; nur eine
// neue Grenze für große Anfragen ändert die Klasse, und dann rechnet advance() von selbst neu (stamp).
final class Summaries
{
    /** Stand der Summen; erhöhen, wenn sich ihr Inhalt ändert: dann rechnet advance() alles neu. */
    public const VERSION = 2;
    /** Höchstzahl der Anfragen je Stück. */
    public const CHUNK = 10000;
    /** Länge einer Viertelstunde in Millisekunden. */
    public const Q_MS = 900000;
    /** Rechenzeit je Aufruf von prepare() in Sekunden. */
    private const BUDGET = 1.5;
    private const TOKENS = '(coalesce(r.input, 0) + coalesce(r.output, 0) + coalesce(r.cache_create, 0) + coalesce(r.cache_read, 0))';
    private const KEY = 'r.user_id, r.ts / 900000, r.model, r.device_id, r.account_id';

    /**
     * Wert von summary_state.version für die Summen, wie dieser Code sie rechnet: VERSION und eine Prüfzahl der Grenzen für
     * große Anfragen aus der Preisliste. Weicht der gespeicherte Wert ab, sind die Summen veraltet.
     */
    public static function stamp(?Prices $prices = null): int
    {
        return (self::VERSION << 32) | crc32((string) json_encode(($prices ?? Prices::load())->thresholds()));
    }

    /** @param int $chunk Höchstzahl der Anfragen je Stück (kleiner nur in Tests) */
    public function __construct(private readonly Database $db, private readonly int $chunk = self::CHUNK)
    {
    }

    /**
     * Rechnet vor einer Auswertung höchstens BUDGET Sekunden weiter, wenn die Summen nicht fertig oder nicht nachgezogen
     * sind; nicht innerhalb einer Transaktion und nicht, solange ein anderer schreibt (dann rechnet die Auswertung aus requests).
     * Scheitert das Rechnen (etwa Speicher des Webspace voll), landet der Fehler im Fehlerprotokoll und die Auswertung
     * rechnet aus requests; eine Lieferung ist dann schon gespeichert.
     */
    public function prepare(): void
    {
        try {
            if ($this->db->inTransaction() || self::current($this->db->pdo())) {
                return;
            }
            $this->advance(self::BUDGET);
        } catch (Throwable $e) {
            error_log('tokenlore: statistics totals: ' . $e->getMessage());
        }
    }

    /**
     * Rechnet in Stücken weiter, bis die Summen fertig und nachgezogen sind oder $budget Sekunden um sind (ein
     * angefangenes Stück wird noch fertig). Wartet nicht auf eine Schreibsperre. true, wenn danach alles fertig ist.
     */
    public function advance(float $budget): bool
    {
        $pdo = $this->db->pdo();
        $start = microtime(true);
        do {
            $done = $this->step($pdo);
            if ($done === null) {
                return false;
            }
        } while (!$done && microtime(true) - $start < $budget);
        return $done;
    }

    /** Ein Stück in eigener Transaktion: true fertig, false noch nicht, null Datenbank belegt. */
    private function step(PDO $pdo): ?bool
    {
        $wait = (int) $pdo->query('PRAGMA busy_timeout')->fetchColumn();
        $pdo->exec('PRAGMA busy_timeout = 0');
        try {
            $pdo->exec('BEGIN IMMEDIATE');
        } catch (Throwable) {
            return null;
        } finally {
            $pdo->exec('PRAGMA busy_timeout = ' . $wait);
        }
        try {
            $done = self::stepIn($pdo, $this->chunk);
            $pdo->exec('COMMIT');
            return $done;
        } catch (Throwable $e) {
            try {
                $pdo->exec('ROLLBACK');
            } catch (Throwable) {
                // Die ursprüngliche Exception ist die wichtigere.
            }
            throw $e;
        }
    }

    /** Ein Stück innerhalb einer Schreibtransaktion. */
    private static function stepIn(PDO $pdo, int $chunk): bool
    {
        $s = self::state($pdo);
        if ((int) $s['version'] !== self::stamp()) {
            $pdo->exec('delete from sum_requests');
            $pdo->exec('delete from sum_labels');
            $max = (int) $pdo->query('select coalesce(max(rowid), 0) from requests')->fetchColumn();
            Sql::run($pdo, 'update summary_state set version = ?, ready = 0, cursor_user = 0, cursor_q = ?, watermark = ?',
                [self::stamp(), PHP_INT_MIN, $max]);
            return false;
        }
        if ((int) $s['ready'] === 0) {
            self::buildChunk($pdo, (int) $s['cursor_user'], (int) $s['cursor_q'], $chunk);
            return false;
        }
        return self::catchUp($pdo, $chunk);
    }

    /** Rechnet die nächsten höchstens $chunk Anfragen ab (Nutzer, Viertelstunde) neu und rückt den Zeiger vor. */
    private static function buildChunk(PDO $pdo, int $user, int $q, int $chunk): void
    {
        if ($q === PHP_INT_MIN) {
            $next = Sql::run($pdo, 'select min(user_id) from requests where user_id > ?', [$user])->fetchColumn();
            if ($next === null || $next === false) {
                $pdo->exec('update summary_state set ready = 1');
                return;
            }
            $user = (int) $next;
            $first = (int) Sql::run($pdo, 'select ts from requests where user_id = ? order by ts limit 1', [$user])->fetchColumn();
            $q = intdiv($first, self::Q_MS);
        }
        $cut = Sql::run($pdo, 'select ts from requests where user_id = ? and ts >= ? order by ts limit 1 offset ' . $chunk,
            [$user, $q * self::Q_MS])->fetchColumn();
        if ($cut === false) {
            self::recompute($pdo, $user, $q, PHP_INT_MAX);
            Sql::run($pdo, 'update summary_state set cursor_user = ?, cursor_q = ?', [$user, PHP_INT_MIN]);
            return;
        }
        $end = max($q + 1, intdiv((int) $cut, self::Q_MS));
        self::recompute($pdo, $user, $q, $end);
        Sql::run($pdo, 'update summary_state set cursor_user = ?, cursor_q = ?', [$user, $end]);
    }

    /**
     * Zieht die Anfragen mit rowid über watermark nach, höchstens $limit (0: alle): ihre Viertelstunden werden neu
     * gerechnet. true, wenn danach nichts mehr fehlt.
     */
    private static function catchUp(PDO $pdo, int $limit): bool
    {
        $w = (int) $pdo->query('select watermark from summary_state')->fetchColumn();
        $max = (int) $pdo->query('select coalesce(max(rowid), 0) from requests')->fetchColumn();
        if ($max <= $w) {
            return true;
        }
        $to = $limit > 0 ? min($max, $w + $limit) : $max;
        $buckets = [];
        foreach (Sql::run($pdo, 'select distinct user_id, ts / 900000 as q from requests where rowid > ? and rowid <= ? order by 1, 2', [$w, $to]) as $b) {
            $buckets[(int) $b['user_id']][] = (int) $b['q'];
        }
        foreach ($buckets as $user => $qs) {
            // Aufeinanderfolgende Viertelstunden in einem Zug.
            $a = $qs[0];
            $prev = $a;
            foreach (array_slice($qs, 1) as $qq) {
                if ($qq !== $prev + 1) {
                    self::recompute($pdo, $user, $a, $prev + 1);
                    $a = $qq;
                }
                $prev = $qq;
            }
            self::recompute($pdo, $user, $a, $prev + 1);
        }
        Sql::run($pdo, 'update summary_state set watermark = ?', [$to]);
        return $to >= $max;
    }

    /**
     * Schreibt die Summen des Nutzers für die Viertelstunden [$from, $to) neu aus requests und request_tools.
     * PHP_INT_MAX als $to: bis zum Ende.
     */
    public static function recompute(PDO $pdo, int $user, int $from, int $to): void
    {
        $end = $to === PHP_INT_MAX ? PHP_INT_MAX : $to * self::Q_MS;
        $args = [$user, $from * self::Q_MS, $end];
        Sql::run($pdo, 'delete from sum_requests where user_id = ? and q >= ? and q < ?', [$user, $from, $to]);
        Sql::run($pdo, "delete from sum_labels where user_id = ? and kind in ('stop', 'agent', 'miss', 'tool') and q >= ? and q < ?", [$user, $from, $to]);
        $where = 'r.user_id = ? and r.ts >= ? and r.ts < ?';
        $tok = self::TOKENS;
        $class = Prices::load()->classSql();
        $per = Src::PER_REQUEST;
        $key = 'user_id, q, off, model, device_id, account_id, session_id, price_class';
        Sql::run($pdo, "insert into sum_requests ($key, n, i, o, cc, cr, c1h, c5m, th, sub, n_think, misses,
                n_plugin, t_plugin, n_agent, t_agent, n_sub, t_sub, first_ts, last_ts, max_o, max_o_ts,
                searches, fetches, cache_1h_over)
            select $key, count(*), sum(coalesce(input, 0)), sum(o0), sum(coalesce(cache_create, 0)), sum(coalesce(cache_read, 0)),
                sum(coalesce(cache_1h, 0)), sum(coalesce(cache_5m, 0)), sum(coalesce(thinking, 0)),
                sum(case when subagent then 1 else 0 end), sum(thinking_duration_ms is not null), sum(cache_miss_reason is not null),
                sum(k = 'plugin'), sum(case when k = 'plugin' then t else 0 end),
                sum(k = 'agent'), sum(case when k = 'agent' then t else 0 end),
                sum(k = 'subagent'), sum(case when k = 'subagent' then t else 0 end),
                min(ts), max(ts), max(o0), min(case when o0 = mo then ts end),
                sum(searches), sum(fetches), sum(cache_1h_over)
            from (select *, max(o0) over (partition by $key) as mo from (
                select r.user_id, r.ts / 900000 as q, r.utc_offset_min as off, r.model, r.device_id, r.account_id, r.session_id,
                    r.ts, r.input, coalesce(r.output, 0) as o0, r.cache_create, r.cache_read, r.cache_1h, r.cache_5m, r.thinking,
                    r.subagent, r.thinking_duration_ms, r.cache_miss_reason, $tok as t,
                    case when r.attribution_plugin is not null then 'plugin' when r.attribution_agent is not null then 'agent'
                         when r.subagent then 'subagent' else 'main' end as k,
                    $class as price_class, {$per['searches']} as searches, {$per['fetches']} as fetches,
                    {$per['cache_1h_over']} as cache_1h_over
                from requests r where $where))
            group by $key", $args);
        $lab = 'insert into sum_labels (user_id, q, model, device_id, account_id, kind, label, plugin, n, t, cnt) ';
        $k = self::KEY;
        Sql::run($pdo, $lab . "select $k, 'stop', r.stop_reason, null, count(*), 0, 0
            from requests r where $where group by $k, r.stop_reason", $args);
        Sql::run($pdo, $lab . "select $k, 'agent', coalesce(r.attribution_agent, r.attribution_plugin), max(r.attribution_plugin), count(*), sum($tok), 0
            from requests r where $where and coalesce(r.attribution_agent, r.attribution_plugin) is not null
            group by $k, coalesce(r.attribution_agent, r.attribution_plugin)", $args);
        Sql::run($pdo, $lab . "select $k, 'miss', r.cache_miss_reason, null, count(*), 0, 0
            from requests r where $where and r.cache_miss_reason is not null group by $k, r.cache_miss_reason", $args);
        Sql::run($pdo, $lab . "select $k, 'tool', t.tool, null, 0, 0, sum(t.count)
            from requests r join request_tools t on t.user_id = r.user_id and t.message_id = r.message_id and t.request_id = r.request_id
            where $where group by $k, t.tool", $args);
    }

    /**
     * Nach dem Einfügen von Anfragen, in derselben Schreibtransaktion: zieht die Summen nach, wenn sie fertig sind,
     * höchstens $limit Anfragen. Was während einer Neuberechnung geliefert wurde, kann mehr sein; das holen prepare()
     * nach der Lieferung und vor den Auswertungen in Stücken nach, bis dahin rechnen die Auswertungen aus requests.
     */
    public static function afterInsert(PDO $pdo, int $limit = self::CHUNK): void
    {
        $s = self::state($pdo);
        if ((int) $s['version'] === self::stamp() && (int) $s['ready'] === 1) {
            self::catchUp($pdo, $limit);
        }
    }

    /** Beim Zusammenlegen von Geräten, in derselben Schreibtransaktion: die Summen von $from gehören danach $into. */
    public static function moveDevice(PDO $pdo, int $uid, int $into, int $from): void
    {
        foreach (['sum_requests', 'sum_labels'] as $t) {
            Sql::run($pdo, "update $t set device_id = ? where user_id = ? and device_id = ?", [$into, $uid, $from]);
        }
    }

    /** Verwirft die Summen; advance() berechnet sie danach von vorn neu (Admin: „Summen neu berechnen“). */
    public function reset(): void
    {
        $this->db->pdo()->exec('update summary_state set version = 0, ready = 0');
    }

    /**
     * Ob die Auswertung für die Nutzer $uids die Summen nutzen darf: fertig, im aktuellen Stand, nachgezogen und keiner
     * dieser Nutzer hat eine Anfrage mit Versatz außerhalb der Viertelstunden ($uids leer: über alle Nutzer). Innerhalb
     * der Lesetransaktion der Auswertung aufrufen (derselbe Stand wie die Abfragen).
     *
     * @param list<int> $uids
     */
    public static function usable(PDO $pdo, array $uids = []): bool
    {
        return self::current($pdo) && !self::odd($pdo, $uids);
    }

    /**
     * Ob einer der Nutzer (leer: irgendeiner) eine Anfrage mit Versatz außerhalb der Viertelstunden hat; liest nur den
     * Teilindex requests_odd_offset_idx.
     *
     * @param list<int> $uids
     */
    private static function odd(PDO $pdo, array $uids): bool
    {
        $in = $uids === [] ? '' : ' and user_id in (' . implode(', ', array_fill(0, count($uids), '?')) . ')';
        return (int) Sql::run($pdo, "select exists(select 1 from requests where utc_offset_min % 15 <> 0$in)", array_values($uids))->fetchColumn() === 1;
    }

    private static function current(PDO $pdo): bool
    {
        $s = self::state($pdo);
        if ((int) $s['version'] !== self::stamp() || (int) $s['ready'] !== 1) {
            return false;
        }
        return (int) $s['watermark'] >= (int) $pdo->query('select coalesce(max(rowid), 0) from requests')->fetchColumn();
    }

    /**
     * Stand für die Admin-Seite: ready (fertig und nachgezogen), progress (0 bis 1, Anteil der eingerechneten Anfragen)
     * und unused (fertig, aber für mindestens einen Nutzer wegen eines Versatzes außerhalb der Viertelstunden nicht genutzt).
     *
     * @return array{ready: bool, progress: float, unused: bool}
     */
    public function status(): array
    {
        $pdo = $this->db->pdo();
        if (self::current($pdo)) {
            return ['ready' => true, 'progress' => 1.0, 'unused' => self::odd($pdo, [])];
        }
        $s = self::state($pdo);
        $total = (int) $pdo->query('select count(*) from requests')->fetchColumn();
        if ($total === 0) {
            return ['ready' => false, 'progress' => 0.0, 'unused' => false];
        }
        if ((int) $s['version'] !== self::stamp()) {
            return ['ready' => false, 'progress' => 0.0, 'unused' => false];
        }
        if ((int) $s['ready'] === 1) {
            $missing = (int) Sql::run($pdo, 'select count(*) from requests where rowid > ?', [(int) $s['watermark']])->fetchColumn();
            return ['ready' => false, 'progress' => 1 - $missing / $total, 'unused' => false];
        }
        $user = (int) $s['cursor_user'];
        $q = (int) $s['cursor_q'];
        $done = (int) Sql::run($pdo, 'select count(*) from requests where user_id < ?', [$user])->fetchColumn();
        if ($q === PHP_INT_MIN) {
            $done += (int) Sql::run($pdo, 'select count(*) from requests where user_id = ?', [$user])->fetchColumn();
        } else {
            $done += (int) Sql::run($pdo, 'select count(*) from requests where user_id = ? and ts < ?', [$user, $q * self::Q_MS])->fetchColumn();
        }
        return ['ready' => false, 'progress' => min(1.0, $done / $total), 'unused' => false];
    }

    /** @return array<string,mixed> */
    private static function state(PDO $pdo): array
    {
        return $pdo->query('select * from summary_state where id = 1')->fetch(PDO::FETCH_ASSOC);
    }
}
