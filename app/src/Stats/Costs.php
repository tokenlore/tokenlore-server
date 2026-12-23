<?php

declare(strict_types=1);

namespace Tokenlore\Stats;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Tokenlore\Db\Database;
use Tokenlore\Util\Sql;

// Geschätzte API-Kosten eines Zeitraums für die Seite „Kosten“: was die Token über die API von Anthropic nach Liste
// (Prices) gekostet hätten. GET /api/stats/costs (ein Nutzer), GET /api/team/costs (Team\Overview::costs).
//
// Die Datenbank liefert nur Token, gruppiert nach allem, was den Preis bestimmt (Modell, Preisklasse, Zeitraum gleicher
// Preise), und nach dem Tag des Betrachters; den Preis dazu rechnet PHP. Alle Beträge bleiben bis zur Antwort ganze
// Zahlen (Prices::UNIT), deshalb ergeben Tage, Modelle und Token-Arten genau die Summe des Zeitraums.
//
// Zeitraum, der gleich lange davor und die Monate der Balken bestehen aus ganzen Tagen des Betrachters. Deshalb liest eine
// Abfrage je zusammenhängendem Stück (windows) alle Tage, und erst PHP verteilt sie; überschneiden dürfen sie sich.
//
// Drei Sorten Modelle: mit Preis (zählen), Claude ohne Preis in der Liste (unknown, macht die Summe unvollständig), nicht
// von Anthropic (foreign, zählt nicht mit). Nur die erste macht einen Tag aktiv.
final class Costs
{
    /** Höchstzahl der Monate in months. */
    public const MONTHS = 12;
    /** Token-Arten der Antwort. */
    public const KINDS = ['input', 'output', 'cache_create', 'cache_read'];
    /** Summe ohne Anfragen (add, sumOut). */
    private const NOTHING = ['cost' => 0, 'requests' => 0, 'incomplete' => false];

    private readonly Closure $clock;
    private readonly Prices $prices;

    /** Ob die letzte Auswertung aus den Summen (Summaries) rechnete; für Tests. */
    public bool $usedSummaries = false;

    /**
     * @param (callable(): int)|null $clock Unix-Sekunden (Standard: time())
     * @param bool $summaries false: immer aus den Einzelanfragen rechnen (Vergleich in Tests)
     * @param Prices|null $prices andere Preisliste (nur in Tests); ihre Grenzen für große Anfragen gelten nicht, die Preisklasse
     *                            kommt immer aus der mitgelieferten Liste
     */
    public function __construct(private readonly Database $db, ?callable $clock = null, private readonly bool $summaries = true, ?Prices $prices = null)
    {
        $this->clock = $clock === null ? time(...) : Closure::fromCallable($clock);
        $this->prices = $prices ?? Prices::load();
    }

    /**
     * Kosten der Nutzer zusammen im Zeitraum und mit den Filtern von GET /api/stats (Stats::parseQuery). Wirft ParamError
     * bei ungültigen Parametern.
     *
     * @param list<int> $uids
     * @param array<array-key,mixed> $query
     * @param bool $byUser zusätzlich by_user: Kosten des Zeitraums je Nutzer
     * @param bool $legacyDays zusätzlich legacy_days: die einzelnen Tage im Zeitraum, an denen es nur Altbestand gibt. Nur
     *                         für die eigenen Kosten; von anderen sind bloß Zeitraum und Summe des Altbestands sichtbar.
     * @return array<string,mixed>
     */
    public function forUsers(array $uids, array $query, bool $byUser = false, bool $legacyDays = false): array
    {
        $now = ($this->clock)();
        [$f, $key] = Stats::parseQuery($query, $now);
        $zone = Stats::zone((string) $f['tz']) ?? throw new ParamError('tz', 'unknown_timezone');
        Src::prepare($this->db, $this->summaries);
        return $this->db->tx(fn(PDO $pdo): array => $this->compute($pdo, array_values($uids), $f, $key, $zone, $now, $byUser, $legacyDays), false);
    }

    /**
     * @param list<int> $uids
     * @param array<string,mixed> $f
     * @return array<string,mixed>
     */
    private function compute(PDO $pdo, array $uids, array $f, string $key, DateTimeZone $zone, int $now, bool $byUser, bool $legacyDays): array
    {
        $today = self::day($now, $zone);
        $current = substr($today, 0, 7);
        // Der Zeitraum als Tage: von (null = offen, „Alles“) bis exklusiv (null = offen, bis jetzt).
        $from = $f['from'] === null ? null : self::day((int) $f['from'], $zone);
        $to = $f['to'] === null ? null : self::day((int) $f['to'], $zone);
        $end = $to ?? self::addDays($today, 1);
        // Gleich viele Kalendertage direkt davor; bei „Alles“ gibt es kein Davor.
        $before = $from === null ? null : [self::addDays($from, -self::daysBetween($from, $end)), $from];
        $single = $from !== null && self::addDays($from, 1) === $end;

        $unfiltered = ['from' => null, 'to' => null] + $f;
        $firstSec = $this->firstRequest($pdo, $uids, $unfiltered);
        $first = $firstSec === null ? null : self::day($firstSec, $zone);
        // Balken: die letzten zwölf Monate, frühestens ab dem ersten mit Anfragen.
        $months = [];
        if ($first !== null) {
            for ($m = max(substr($first, 0, 7), self::addMonths($current, 1 - self::MONTHS)); $m <= $current; $m = self::addMonths($m, 1)) {
                $months[$m] = self::NOTHING;
            }
        }

        $total = $previous = self::NOTHING;
        $days = $models = $unknown = $foreign = $used = $seen = [];
        $kinds = array_fill_keys(self::KINDS, ['cost' => 0, 'tokens' => 0]);
        $search = ['cost' => 0, 'searches' => 0];
        $parts = [[$from, $to]];
        if ($before !== null) {
            $parts[] = $before;
        }
        if ($months !== []) {
            $parts[] = [array_key_first($months) . '-01', self::addMonths($current, 1) . '-01'];
        }
        foreach (self::windows($first, $parts) as [$a, $b]) {
            foreach ($this->rows($pdo, $uids, $f, $zone, $a, $b, $now, "date({ms} / 1000 + z.o, 'unixepoch')") as $row) {
                $day = (string) $row['g'];
                $m = substr($day, 0, 7);
                $c = $this->price($row);
                if (isset($months[$m])) {
                    $months[$m] = self::add($months[$m], $c);
                }
                if ($before !== null && $day >= $before[0] && $day < $before[1]) {
                    $previous = self::add($previous, $c);
                }
                if (($from !== null && $day < $from) || ($to !== null && $day >= $to)) {
                    continue;
                }
                $seen[$day] = true;
                $total = self::add($total, $c);
                $name = $c['model'];
                if ($c['cost'] === null) {
                    if ($c['foreign']) {
                        $foreign[$name] = ($foreign[$name] ?? 0) + $c['tokens'];
                    } else {
                        $unknown[$name] = ($unknown[$name] ?? 0) + $c['tokens'];
                    }
                    continue;
                }
                $used[$name][$c['kind']] = true;
                $models[$name] ??= ['cost' => 0, 'tokens' => 0, 'requests' => 0, 'searches' => 0];
                $models[$name]['cost'] += $c['cost'];
                $models[$name]['tokens'] += $c['tokens'];
                $models[$name]['requests'] += $c['requests'];
                $models[$name]['searches'] += $c['searches'];
                $days[$day] = self::addSplit($days[$day] ?? self::noSplit(), $c);
                foreach (self::KINDS as $k) {
                    $kinds[$k]['cost'] += $c['kinds'][$k];
                    $kinds[$k]['tokens'] += (int) $row[$k];
                }
                $search['cost'] += $c['search_cost'];
                $search['searches'] += $c['searches'];
            }
        }
        ksort($days);
        self::sortBy($models, 'cost');
        arsort($unknown);
        arsort($foreign);

        $hours = $single ? $this->hours($pdo, $uids, $f, $zone, $first, $from, $to, $now) : null;
        $top = self::top($days);
        $topHour = $hours === null ? null : self::top($hours);
        $priceFrom = $f['from'] ?? $firstSec ?? $now;
        $legacy = Stats::legacy($pdo, $uids, $unfiltered, $zone);
        $res = [
            'range' => Stats::rangeOut($key, $f, $now),
            'first_day' => $first,
            'today' => $today,
        ] + self::sumOut($total) + [
            'active_days' => count($days),
            'top_day' => $top === null ? null : ['date' => $top, 'cost' => self::usd($days[$top]['cost'])],
            'top_hour' => $topHour === null ? null : ['hour' => $topHour, 'cost' => self::usd($hours[$topHour]['cost'])],
            'previous' => $before === null ? null : ['from' => $before[0], 'to' => self::addDays($before[1], -1)] + self::sumOut($previous),
            'days' => array_map(static fn(string $day, array $d): array => ['date' => $day] + self::splitOut($d), array_keys($days), $days),
            'hours' => $hours === null ? null : array_map(self::splitOut(...), $hours),
            'models' => array_map(static fn(string $name, array $m): array => ['model' => $name, 'cost' => self::usd($m['cost'])] + $m, array_keys($models), $models),
            'kinds' => array_map(static fn(array $k): array => ['cost' => self::usd($k['cost'])] + $k, $kinds + ['web_search' => $search]),
            'unknown' => self::tokensOut($unknown),
            'foreign' => self::tokensOut($foreign),
            'months' => array_map(static fn(string $m, array $sum): array => ['month' => $m] + self::sumOut($sum), array_keys($months), $months),
            'prices' => ['checked' => $this->prices->checked()] + $this->prices->rules() + [
                'rows' => $this->prices->rows(array_map(static fn(array $u): array => array_values(array_intersect(['token', 'fast', 'large'], array_keys($u))),
                    array_replace($models, $used)), gmdate('Y-m-d', $priceFrom), gmdate('Y-m-d', min(($f['to'] ?? PHP_INT_MAX) - 1, max($priceFrom, $now)))),
            ],
            // Ohne Gerät; hängt nicht am gewählten Zeitraum.
            'legacy' => $legacy === null ? null : ['first' => $legacy['first'], 'last' => $legacy['last'], 'tokens' => $legacy['tokens']],
        ];
        if ($legacyDays) {
            $res['legacy_days'] = array_values(array_filter(array_column($legacy['daily'] ?? [], 'date'), static fn(string $d): bool
                => !isset($seen[$d]) && ($from === null || $d >= $from) && $d < $end));
        }
        if ($byUser) {
            $res['by_user'] = $this->byUser($pdo, $uids, $f, $zone, $first, $from, $to, $now);
        }
        return $res;
    }

    /**
     * Kosten des Zeitraums je Stunde des Betrachters (0 bis 23), wie hourly_kinds in Stats: Kommt eine Stunde bei der
     * Zeitumstellung zweimal vor, zählt sie zusammen.
     *
     * @param list<int> $uids
     * @param array<string,mixed> $f
     * @return list<array<string,mixed>>
     */
    private function hours(PDO $pdo, array $uids, array $f, DateTimeZone $zone, ?string $first, ?string $from, ?string $to, int $now): array
    {
        $out = array_fill(0, 24, self::noSplit());
        foreach (self::windows($first, [[$from, $to]]) as [$a, $b]) {
            foreach ($this->rows($pdo, $uids, $f, $zone, $a, $b, $now, "cast(strftime('%H', {ms} / 1000 + z.o, 'unixepoch') as integer)") as $row) {
                $c = $this->price($row);
                if ($c['cost'] !== null) {
                    $out[(int) $row['g']] = self::addSplit($out[(int) $row['g']], $c);
                }
            }
        }
        return $out;
    }

    /**
     * Kosten des Zeitraums je Nutzer, auch ohne Anfragen (0), der teuerste zuerst, bei Gleichstand nach Name.
     *
     * @param list<int> $uids
     * @param array<string,mixed> $f
     * @return list<array<string,mixed>>
     */
    private function byUser(PDO $pdo, array $uids, array $f, DateTimeZone $zone, ?string $first, ?string $from, ?string $to, int $now): array
    {
        [$uc, $ua] = Stats::userCond('id', $uids);
        $users = Sql::run($pdo, "select id, username from users where $uc", $ua)->fetchAll(PDO::FETCH_KEY_PAIR);
        $sums = array_fill_keys(array_keys($users), self::NOTHING);
        foreach (self::windows($first, [[$from, $to]]) as [$a, $b]) {
            foreach ($this->rows($pdo, $uids, $f, $zone, $a, $b, $now, 'r.user_id') as $row) {
                $sums[(int) $row['g']] = self::add($sums[(int) $row['g']], $this->price($row));
            }
        }
        uksort($sums, static fn(int $a, int $b): int => $sums[$b]['cost'] <=> $sums[$a]['cost'] ?: strcmp((string) $users[$a], (string) $users[$b]));
        return array_map(static fn(int $id, array $s): array => ['user_id' => $id, 'username' => (string) $users[$id]] + self::sumOut($s), array_keys($sums), $sums);
    }

    /**
     * Token und Suchen der Tage $first bis $end (exklusiv, null = offen), gruppiert nach $group, Modell, Preisklasse und
     * Zeitraum gleicher Preise (price_day: ein Tag darin, UTC).
     *
     * @param list<int> $uids
     * @param array<string,mixed> $f
     * @param string $group SQL-Ausdruck für g; {ms} steht für den Zeitpunkt, z.o für den Versatz der Zeitzone
     * @return iterable<array<string,mixed>>
     */
    private function rows(PDO $pdo, array $uids, array $f, DateTimeZone $zone, string $first, ?string $end, int $now, string $group): iterable
    {
        $from = self::midnight($first, $zone);
        $to = $end === null ? null : self::midnight($end, $zone);
        $f = ['from' => $from, 'to' => $to] + $f;
        // Offen endet auch der letzte Abschnitt; eine Uhr, die etwas vorgeht, fällt also nicht heraus.
        $segments = $this->segments($zone, $from * 1000, ($to ?? max($now, $from) + 1) * 1000 - 1);
        $src = $this->source($pdo, $f, $uids, $segments);
        $this->usedSummaries = $src->sum;
        [$uc, $ua] = Stats::userCond('r.user_id', $uids);
        [$fc, $fa] = $src->conds($f);
        $cond = implode(' and ', array_merge([$uc], $fc));
        $args = [];
        foreach ($segments as $s) {
            array_push($args, ...$s);
        }
        $g = str_replace('{ms}', $src->ms, $group);
        // cross join hält SQLite davon ab, die Anfragen je Abschnitt einmal ganz zu lesen.
        return Sql::run($pdo, 'with z(s, e, o, p) as (values ' . implode(', ', array_fill(0, count($segments), '(?, ?, ?, ?)')) . ")
                select $g as g, r.model as model, {$src->class} as class, z.p as price_day, {$src->n} as n,
                       {$src->col('input')} as input, {$src->col('output')} as output,
                       {$src->col('cache_create')} as cache_create, {$src->col('cache_read')} as cache_read,
                       {$src->col('cache_1h')} - {$src->col('cache_1h_over')} as write_1h, {$src->col('searches')} as searches
                  from {$src->from} cross join z on {$src->ms} >= z.s and {$src->ms} < z.e
                 where $cond group by g, r.model, class, z.p", array_merge($args, $ua, $fa));
    }

    /**
     * Abschnitte wie Stats::segments, zusätzlich an jedem Preiswechsel geteilt, mit einem Tag (UTC) aus dem Abschnitt:
     * [von ms, bis ms exklusiv, Versatz in Sekunden, Tag].
     *
     * @return list<array{int,int,int,string}>
     */
    private function segments(DateTimeZone $zone, int $firstMs, int $lastMs): array
    {
        $cuts = [];
        foreach ($this->prices->changes() as $day) {
            $ms = (new DateTimeImmutable($day, new DateTimeZone('UTC')))->getTimestamp() * 1000;
            if ($ms > $firstMs && $ms <= $lastMs) {
                $cuts[] = $ms;
            }
        }
        $out = [];
        foreach (Stats::segments($zone, $firstMs, $lastMs) as [$s, $e, $o]) {
            $inside = array_values(array_filter($cuts, static fn(int $c): bool => $c > $s && $c < $e));
            foreach ([$s, ...$inside] as $i => $start) {
                $out[] = [$start, $inside[$i] ?? $e, $o, gmdate('Y-m-d', intdiv(max($start, $firstMs), 1000))];
            }
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $f
     * @param list<int> $uids
     * @param list<array{int,int,int,string}> $segments
     */
    private function source(PDO $pdo, array $f, array $uids, array $segments): Src
    {
        return Src::aligned($segments) ? Src::pick($pdo, $f, $this->summaries, $uids) : Src::raw();
    }

    /**
     * Kosten einer Zeile aus rows() in Einheiten von Prices; cost ist null, wenn das Modell nicht zählt.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function price(array $row): array
    {
        $claude = Prices::isClaude((string) $row['model']);
        $name = $claude ? Prices::name((string) $row['model']) : (string) $row['model'];
        $out = ['model' => $name, 'foreign' => !$claude, 'cost' => null, 'requests' => (int) $row['n'], 'tokens' => 0, 'searches' => (int) $row['searches']];
        foreach (self::KINDS as $k) {
            $out['tokens'] += (int) $row[$k];
        }
        [$day, $class] = [(string) $row['price_day'], (int) $row['class']];
        $rate = $claude ? $this->prices->rates($name, $day, $class) : null;
        if ($rate === null) {
            return $out;
        }
        // Was keiner Dauer zugeordnet ist, zählt als 5 Minuten (Vorgabe der API).
        $hour = (int) $row['write_1h'];
        $out['kinds'] = [
            'input' => (int) $row['input'] * $rate['input'],
            'output' => (int) $row['output'] * $rate['output'],
            'cache_create' => ((int) $row['cache_create'] - $hour) * $rate['write_5m'] + $hour * $rate['write_1h'],
            'cache_read' => (int) $row['cache_read'] * $rate['cache_read'],
        ];
        $out['search_cost'] = $out['searches'] * $this->prices->search();
        $out['cost'] = array_sum($out['kinds']) + $out['search_cost'];
        $out['kind'] = $this->prices->kind($name, $day, $class);
        return $out;
    }

    /**
     * Zeitpunkt der ersten Anfrage im Filter in Unix-Sekunden, gleich welches Modell (aus den Summen: Beginn ihrer
     * Viertelstunde); null ohne Anfragen.
     *
     * @param list<int> $uids
     * @param array<string,mixed> $f Filter ohne Zeitraum
     */
    private function firstRequest(PDO $pdo, array $uids, array $f): ?int
    {
        $src = Src::pick($pdo, $f, $this->summaries, $uids);
        $this->usedSummaries = $src->sum;
        [$fc, $fa] = $src->conds($f);
        $order = $src->sum ? 'r.q' : 'r.ts';
        $first = null;
        // Je Nutzer die erste Zeile im Index (user_id, Zeit).
        foreach ($uids as $uid) {
            $ms = Sql::run($pdo, "select {$src->ms} from {$src->from} where " . implode(' and ', ['r.user_id = ?', ...$fc])
                . " order by $order limit 1", array_merge([$uid], $fa))->fetchColumn();
            if ($ms !== false && ($first === null || (int) $ms < $first)) {
                $first = (int) $ms;
            }
        }
        return $first === null ? null : intdiv($first, 1000);
    }

    /**
     * Fasst Spannen von Tagen [von, bis exklusiv] (null = offen), die sich überschneiden oder berühren, zusammen, damit kein
     * Tag zweimal gelesen wird. Vor dem Tag der ersten Anfrage $first gibt es nichts zu lesen; ohne ihn (null) gar nichts.
     *
     * @param list<array{?string,?string}> $parts
     * @return list<array{string,?string}>
     */
    private static function windows(?string $first, array $parts): array
    {
        if ($first === null) {
            return [];
        }
        $parts = array_map(static fn(array $p): array => [max($first, $p[0] ?? $first), $p[1]], $parts);
        $parts = array_filter($parts, static fn(array $p): bool => $p[1] === null || $p[0] < $p[1]);
        usort($parts, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $out = [];
        foreach ($parts as [$a, $b]) {
            $i = count($out) - 1;
            if ($i >= 0 && ($out[$i][1] === null || $a <= $out[$i][1])) {
                $out[$i][1] = $out[$i][1] === null || $b === null ? null : max($out[$i][1], $b);
            } else {
                $out[] = [$a, $b];
            }
        }
        return $out;
    }

    /** Beginn des Tages (JJJJ-MM-TT) in der Zeitzone, in Unix-Sekunden. */
    private static function midnight(string $day, DateTimeZone $zone): int
    {
        return (new DateTimeImmutable($day . ' 00:00:00', $zone))->getTimestamp();
    }

    private static function day(int $sec, DateTimeZone $zone): string
    {
        return (new DateTimeImmutable('@' . $sec))->setTimezone($zone)->format('Y-m-d');
    }

    private static function addMonths(string $month, int $n): string
    {
        [$y, $m] = array_map('intval', explode('-', $month));
        $i = $y * 12 + $m - 1 + $n;
        return sprintf('%04d-%02d', intdiv($i, 12), $i % 12 + 1);
    }

    private static function addDays(string $day, int $n): string
    {
        return (new DateTimeImmutable($day, new DateTimeZone('UTC')))->modify(sprintf('%+d days', $n))->format('Y-m-d');
    }

    /** Kalendertage von $from bis $to (exklusiv). */
    private static function daysBetween(string $from, string $to): int
    {
        $utc = new DateTimeZone('UTC');
        return (int) (new DateTimeImmutable($from, $utc))->diff(new DateTimeImmutable($to, $utc))->days;
    }

    /** @return array{cost:int,kinds:array<string,int>,models:array<string,int>} */
    private static function noSplit(): array
    {
        return ['cost' => 0, 'kinds' => array_fill_keys([...self::KINDS, 'web_search'], 0), 'models' => []];
    }

    /**
     * Zählt eine Zeile zu einem Tag oder einer Stunde.
     *
     * @param array{cost:int,kinds:array<string,int>,models:array<string,int>} $sum
     * @param array<string,mixed> $c Ergebnis von price() mit Preis
     * @return array{cost:int,kinds:array<string,int>,models:array<string,int>}
     */
    private static function addSplit(array $sum, array $c): array
    {
        $sum['cost'] += $c['cost'];
        $sum['models'][$c['model']] = ($sum['models'][$c['model']] ?? 0) + $c['cost'];
        foreach ($c['kinds'] + ['web_search' => $c['search_cost']] as $k => $v) {
            $sum['kinds'][$k] += $v;
        }
        return $sum;
    }

    /**
     * @param array{cost:int,kinds:array<string,int>,models:array<string,int>} $d
     * @return array<string,mixed>
     */
    private static function splitOut(array $d): array
    {
        return ['cost' => self::usd($d['cost'])] + array_map(self::usd(...), $d['kinds']) + ['models' => (object) array_map(self::usd(...), $d['models'])];
    }

    /**
     * Schlüssel des teuersten Eintrags, bei Gleichstand der erste; null, wenn es keinen gibt oder alles nichts kostet.
     *
     * @template K of array-key
     * @param array<K,array{cost:int,...}> $rows
     * @return K|null
     */
    private static function top(array $rows): string|int|null
    {
        $top = null;
        foreach ($rows as $k => $d) {
            if ($d['cost'] > ($top === null ? 0 : $rows[$top]['cost'])) {
                $top = $k;
            }
        }
        return $top;
    }

    /**
     * @param array{cost:int,requests:int,incomplete:bool} $sum
     * @param array<string,mixed> $c Ergebnis von price()
     * @return array{cost:int,requests:int,incomplete:bool}
     */
    private static function add(array $sum, array $c): array
    {
        if ($c['cost'] !== null) {
            $sum['cost'] += $c['cost'];
            $sum['requests'] += $c['requests'];
        } elseif (!$c['foreign']) {
            $sum['incomplete'] = true;
        }
        return $sum;
    }

    /**
     * @param array{cost:int,requests:int,incomplete:bool} $m
     * @return array{cost:float,requests:int,incomplete:bool}
     */
    private static function sumOut(array $m): array
    {
        return ['cost' => self::usd($m['cost'])] + $m;
    }

    /**
     * @param array<string,int> $tokens
     * @return list<array{model:string,tokens:int}>
     */
    private static function tokensOut(array $tokens): array
    {
        return array_map(static fn(string $m, int $t): array => ['model' => $m, 'tokens' => $t], array_map('strval', array_keys($tokens)), $tokens);
    }

    /** @param array<string,array<string,int>> $rows */
    private static function sortBy(array &$rows, string $key): void
    {
        uksort($rows, static fn(string $a, string $b): int => $rows[$b][$key] <=> $rows[$a][$key] ?: strcmp($a, $b));
    }

    private static function usd(int|float $units): float
    {
        return $units / Prices::UNIT;
    }
}
