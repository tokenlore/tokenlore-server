<?php

declare(strict_types=1);

namespace Tokenlore\Stats;

use PDO;
use Tokenlore\Db\Database;

// Quelle einer Auswertung (Alias r): die Einzelanfragen (requests) oder ihre Summen je Viertelstunde (sum_requests,
// Summaries). Dieselbe Abfrage mit den Bausteinen dieser Klasse liefert aus beiden Quellen dieselben Zahlen, solange
// alle Zeitgrenzen auf Viertelstunden liegen (aligned).
final class Src
{
    /** Tabelle mit Alias r. */
    public readonly string $from;
    /** Zahl der Anfragen (Aggregat). */
    public readonly string $n;
    /** Summe der Token aller Arten (Aggregat, NULL ohne Zeilen). */
    public readonly string $tokens;
    /** Lokaler Tag der Arbeit (JJJJ-MM-TT) je Zeile. */
    public readonly string $localDay;
    /** Ortszeit der Arbeit in Unix-Sekunden je Zeile. */
    public readonly string $localSec;
    /** Zeitpunkt in Millisekunden je Zeile, für die Abschnitte der Zeitzone (bei den Summen der Beginn der Viertelstunde). */
    public readonly string $ms;
    /** Erste und letzte Anfrage (Aggregat, Millisekunden). */
    public readonly string $first;
    public readonly string $last;
    /** Preisklasse je Zeile (Prices::classSql). */
    public readonly string $class;

    private function __construct(public readonly bool $sum)
    {
        $this->from = $sum ? 'sum_requests r' : 'requests r';
        $this->n = $sum ? 'sum(r.n)' : 'count(*)';
        $this->tokens = $sum ? 'sum(r.i + r.o + r.cc + r.cr)' : 'sum(' . Stats::TOKENS . ')';
        $this->localSec = $sum ? '(r.q * 900 + r.off * 60)' : '(r.ts / 1000 + r.utc_offset_min * 60)';
        $this->localDay = "date({$this->localSec}, 'unixepoch')";
        $this->ms = $sum ? '(r.q * 900000)' : 'r.ts';
        $this->first = $sum ? 'min(r.first_ts)' : 'min(r.ts)';
        $this->last = $sum ? 'max(r.last_ts)' : 'max(r.ts)';
        $this->class = $sum ? 'r.price_class' : Prices::load()->classSql();
    }

    public static function raw(): self
    {
        return new self(false);
    }

    /**
     * Die Summen, wenn sie für die Nutzer $uids nutzbar sind (Summaries::usable) und der Zeitraum des Filters auf
     * Viertelstunden liegt; sonst die Einzelanfragen. $allow false: immer die Einzelanfragen. Innerhalb der
     * Lesetransaktion aufrufen.
     *
     * @param array<string,mixed> $f Filter wie Stats::NO_FILTER
     * @param list<int> $uids die Nutzer der Auswertung
     */
    public static function pick(PDO $pdo, array $f, bool $allow, array $uids): self
    {
        $f += Stats::NO_FILTER;
        foreach (['from', 'to'] as $k) {
            if ($f[$k] !== null && (int) $f[$k] % 900 !== 0) {
                return self::raw();
            }
        }
        return $allow && Summaries::usable($pdo, $uids) ? new self(true) : self::raw();
    }

    /** Rechnet die Summen vor einer Auswertung weiter (Summaries::prepare), wenn $allow. */
    public static function prepare(Database $db, bool $allow): void
    {
        if ($allow) {
            (new Summaries($db))->prepare();
        }
    }

    /**
     * Kennzahlen, die je Anfrage aus mehreren Werten entstehen (Alias r = requests), auch für Summaries::recompute:
     * searches und fetches sind Aufrufe der Werkzeuge WebSearch und WebFetch plus die in usage gemeldeten des Servers;
     * cache_1h_over ist, was cache_1h über cache_create hinaus hat (nur bei widersprüchlichen Angaben, sonst 0).
     */
    public const PER_REQUEST = [
        'searches' => "(coalesce(r.web_search, 0) + coalesce((select t.count from request_tools t where t.message_id = r.message_id"
            . " and t.request_id = r.request_id and t.tool = 'WebSearch' and t.user_id = r.user_id), 0))",
        'fetches' => "(coalesce(r.web_fetch, 0) + coalesce((select t.count from request_tools t where t.message_id = r.message_id"
            . " and t.request_id = r.request_id and t.tool = 'WebFetch' and t.user_id = r.user_id), 0))",
        'cache_1h_over' => 'max(coalesce(r.cache_1h, 0) - coalesce(r.cache_create, 0), 0)',
    ];

    /**
     * Summe einer Spalte der Einzelanfragen (input, output, cache_create, cache_read, cache_1h, cache_5m, thinking) oder
     * einer Kennzahl aus PER_REQUEST, 0 ohne Zeilen.
     */
    public function col(string $c): string
    {
        if (isset(self::PER_REQUEST[$c])) {
            return 'coalesce(sum(' . ($this->sum ? "r.$c" : self::PER_REQUEST[$c]) . '), 0)';
        }
        $map = ['input' => 'i', 'output' => 'o', 'cache_create' => 'cc', 'cache_read' => 'cr', 'cache_1h' => 'c1h', 'cache_5m' => 'c5m', 'thinking' => 'th'];
        return $this->sum ? "coalesce(sum(r.{$map[$c]}), 0)" : "coalesce(sum(r.$c), 0)";
    }

    /**
     * Bedingungen des Filters ohne die Nutzerbedingung (Alias r); Werte nur als Parameter.
     *
     * @param array<string,mixed> $f
     * @return array{0: list<string>, 1: list<int|string>}
     */
    public function conds(array $f): array
    {
        if (!$this->sum) {
            return Stats::filterConds($f);
        }
        $f += Stats::NO_FILTER;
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
            $conds[] = 'r.q >= ?';
            $args[] = intdiv((int) $f['from'], 900);
        }
        if ($f['to'] !== null) {
            $conds[] = 'r.q < ?';
            $args[] = intdiv((int) $f['to'], 900);
        }
        return [$conds, $args];
    }

    /**
     * Ob die Abschnitte der Zeitzone (Stats::segments: von ms, bis ms, Versatz s) auf Viertelstunden liegen; sonst
     * rechnen die Abfragen in der Zeit des Betrachters aus den Einzelanfragen.
     *
     * @param list<array{int,int,int}> $segments
     */
    public static function aligned(array $segments): bool
    {
        foreach ($segments as [$s, $e, $o]) {
            if (($s !== PHP_INT_MIN && $s % Summaries::Q_MS !== 0) || ($e !== PHP_INT_MAX && $e % Summaries::Q_MS !== 0) || $o % 900 !== 0) {
                return false;
            }
        }
        return true;
    }
}
