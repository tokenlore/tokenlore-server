<?php

declare(strict_types=1);

namespace Tokenlore\Stats;

// Preisliste (app/prices.php) und Preis je Token für die Kosten (Costs). Rechnet in ganzen Billionstel Dollar (UNIT),
// damit Summen über Tage, Modelle und Token-Arten genau aufgehen und die Reihenfolge des Addierens nichts ändert;
// jeder Preis der Liste mal jedem Faktor ist darin eine ganze Zahl (geprüft in PricesTest).
//
// Was den Preis einer Anfrage neben Modell und Tag bestimmt, steht als Summe von Bits in ihrer Preisklasse (classSql).
// Die Summen je Viertelstunde (Summaries) trennen danach; fast alle Anfragen haben Klasse 0.
final class Prices
{
    /** Einheiten je Dollar. */
    public const UNIT = 1_000_000_000_000;

    /** Bits der Preisklasse. */
    public const FAST = 1;
    public const US = 2;
    public const BATCH = 4;
    public const LARGE = 8;

    /** Token-Arten mit eigenem Preis, in der Reihenfolge von token in der Liste. */
    public const RATES = ['input', 'write_5m', 'write_1h', 'cache_read', 'output'];

    private static ?self $default = null;

    /** @var array<string,array<string,int>|null> Preise je Token, je Modell, Tag und Klasse */
    private array $cache = [];

    /** @param array<string,mixed> $list Aufbau wie app/prices.php */
    public function __construct(private readonly array $list)
    {
    }

    /** Die mitgelieferte Liste. */
    public static function load(): self
    {
        return self::$default ??= new self(require dirname(__DIR__, 2) . '/prices.php');
    }

    /** Ob das Modell von Anthropic ist: claude-…, auch hinter einem Vorsatz mit Punkt (us.anthropic.claude-…). */
    public static function isClaude(string $model): bool
    {
        return preg_match('/^(?:[A-Za-z0-9_-]+\.)*claude-/', $model) === 1;
    }

    /**
     * Einheitlicher Name eines Claude-Modells: claude-<familie>-<haupt>[-<neben>], ohne Vorsatz, Datum und Fassung, auch aus
     * dem alten Schema (claude-3-5-haiku-20241022). Passt der Name zu keinem Schema: der Name ohne Vorsatz.
     */
    public static function name(string $model): string
    {
        $bare = (string) preg_replace('/^(?:[A-Za-z0-9_-]+\.)*(?=claude-)/', '', $model);
        $version = '(\d{1,2})(?:[-.](\d{1,2}))?';
        $end = '(?:-\d{8}|-latest)?(?:-v\d+)?\z/';
        if (preg_match('/^claude-([a-z]+)-' . $version . $end, $bare, $m) === 1) {
            [$family, $major, $minor] = [$m[1], $m[2], $m[3] ?? ''];
        } elseif (preg_match('/^claude-' . $version . '-([a-z]+)' . $end, $bare, $m) === 1) {
            [$major, $minor, $family] = [$m[1], $m[2], $m[3]];
        } else {
            return $bare;
        }
        // claude-opus-4-0 ist ein anderer Name für claude-opus-4.
        return "claude-$family-$major" . ((int) $minor === 0 ? '' : '-' . $minor);
    }

    /** Ob die Liste das Modell (name()) kennt. */
    public function knows(string $name): bool
    {
        return isset($this->list['models'][$name]);
    }

    /** Tag der letzten Prüfung (JJJJ-MM-TT). */
    public function checked(): string
    {
        return $this->list['checked'];
    }

    /** Preis einer Websuche in Einheiten. */
    public function search(): int
    {
        return (int) round($this->list['web_search'] * self::UNIT);
    }

    /**
     * Preise je Token in Einheiten (Schlüssel RATES) für das Modell (name()) am Tag $day (JJJJ-MM-TT, UTC) in der
     * Preisklasse $class; null ohne Preis. „fast“ ohne Fast-Preis und „us“ vor Version us.from_version: normaler Preis.
     *
     * @return array<string,int>|null
     */
    public function rates(string $name, string $day, int $class): ?array
    {
        $id = "$name $day $class";
        if (!array_key_exists($id, $this->cache)) {
            $this->cache[$id] = $this->compute($name, $day, $class);
        }
        return $this->cache[$id];
    }

    /** @return array<string,int>|null */
    private function compute(string $name, string $day, int $class): ?array
    {
        if (!$this->knows($name)) {
            return null;
        }
        $factor = 1.0;
        if (($class & self::US) !== 0 && $this->hasUsFactor($name)) {
            $factor *= $this->list['us']['factor'];
        }
        if (($class & self::BATCH) !== 0) {
            $factor *= $this->list['batch'];
        }
        return array_map(static fn(float $usd): int => (int) round($usd * $factor * self::UNIT / 1_000_000), self::table($this->entry($name, $day), $this->kind($name, $day, $class)));
    }

    /** @return array<string,mixed> Eintrag, der am Tag gilt; vor dem ersten bekannten Preis der erste */
    private function entry(string $name, string $day): array
    {
        $entry = $this->list['models'][$name][0];
        foreach ($this->list['models'][$name] as $e) {
            if ($e['from'] <= $day) {
                $entry = $e;
            }
        }
        return $entry;
    }

    /** Welche Preise des Modells (token, fast, large) am Tag für die Klasse gelten; das Modell muss in der Liste stehen. */
    public function kind(string $name, string $day, int $class): string
    {
        $entry = $this->entry($name, $day);
        return ($class & self::FAST) !== 0 && isset($entry['fast']) ? 'fast'
            : (($class & self::LARGE) !== 0 && isset($entry['large']) ? 'large' : 'token');
    }

    private function hasUsFactor(string $name): bool
    {
        return preg_match('/-(\d+)(?:-(\d+))?\z/', $name, $m) === 1
            && version_compare($m[1] . '.' . ($m[2] ?? '0'), $this->list['us']['from_version'], '>=');
    }

    /**
     * Preise eines Eintrags je Million Token in Dollar, ohne Faktoren.
     *
     * @param array<string,mixed> $entry
     * @param string $kind token, fast oder large
     * @return array<string,float>
     */
    private static function table(array $entry, string $kind): array
    {
        $base = array_combine(self::RATES, array_map('floatval', $kind === 'large' ? $entry['large']['token'] : $entry['token']));
        if ($kind !== 'fast') {
            return $base;
        }
        [$in, $out] = array_map('floatval', $entry['fast']);
        // Auf 1e-9 Dollar gerundet: gleicht nur den Rechenfehler der Gleitkommazahlen aus.
        $cache = static fn(string $k): float => round($in * $base[$k] / $base['input'], 9);
        return ['input' => $in, 'write_5m' => $cache('write_5m'), 'write_1h' => $cache('write_1h'), 'cache_read' => $cache('cache_read'), 'output' => $out];
    }

    /**
     * Tage (JJJJ-MM-TT, UTC), an denen sich irgendein Preis ändert, aufsteigend; der erste Preis eines Modells zählt nicht,
     * er gilt auch davor.
     *
     * @return list<string>
     */
    public function changes(): array
    {
        $days = [];
        foreach ($this->list['models'] as $entries) {
            foreach (array_slice($entries, 1) as $e) {
                $days[$e['from']] = true;
            }
        }
        ksort($days);
        return array_map('strval', array_keys($days));
    }

    /**
     * Preise zum Anzeigen (Dollar je Million Token) für die Modelle und Arten, die vorkamen, soweit sie zwischen den Tagen
     * $first und $last (JJJJ-MM-TT, UTC, beide inklusive) galten. Wechselt ein Preis in dieser Zeit, steht jeder mit seinem
     * from da; sonst ist from null. Wo ein Eintrag den Preis für fast oder large nicht hat, gilt wie in kind() der normale:
     * Beginnt oder endet ein solcher Preis in dieser Zeit, ist auch das ein Wechsel. Galt er darin gar nicht, fehlt die Art.
     *
     * @param array<string,list<string>> $used Modell (name()) => Arten (token, fast, large)
     * @return list<array<string,mixed>>
     */
    public function rows(array $used, string $first, string $last): array
    {
        $out = [];
        foreach ($used as $name => $kinds) {
            $entries = $this->list['models'][$name] ?? [];
            foreach ($kinds as $kind) {
                $rows = [];
                $applied = false;
                foreach ($entries as $i => $e) {
                    if (($i > 0 && $e['from'] > $last) || (isset($entries[$i + 1]) && $entries[$i + 1]['from'] <= $first)) {
                        continue;
                    }
                    $applied = $applied || isset($e[$kind]);
                    $prices = self::table($e, isset($e[$kind]) ? $kind : 'token');
                    // Ein Eintrag, der nur eine andere Art ändert, ist für diese kein neuer Preis.
                    if ($rows === [] || $rows[count($rows) - 1]['prices'] !== $prices) {
                        $rows[] = ['from' => $e['from'], 'prices' => $prices];
                    }
                }
                foreach ($applied ? $rows : [] as $r) {
                    $out[] = ['model' => $name, 'kind' => $kind, 'over' => $kind === 'large' ? $this->threshold($name) : null,
                        'from' => count($rows) > 1 ? $r['from'] : null] + $r['prices'];
                }
            }
        }
        return $out;
    }

    /**
     * Regeln für die Antwort: Preis je Suche und Faktoren.
     *
     * @return array{web_search: float, us_factor: float, us_from_version: string, batch_factor: float}
     */
    public function rules(): array
    {
        return ['web_search' => (float) $this->list['web_search'], 'us_factor' => (float) $this->list['us']['factor'],
            'us_from_version' => $this->list['us']['from_version'], 'batch_factor' => (float) $this->list['batch']];
    }

    /**
     * Grenzen für große Anfragen je Modell. Sie stecken in den Summen (classSql); Summaries::stamp erkennt an ihnen, dass die
     * Summen neu zu rechnen sind.
     *
     * @return array<string,int>
     */
    public function thresholds(): array
    {
        $out = [];
        foreach (array_keys($this->list['models']) as $name) {
            if (($n = $this->threshold($name)) !== null) {
                $out[$name] = $n;
            }
        }
        ksort($out);
        return $out;
    }

    private function threshold(string $name): ?int
    {
        foreach ($this->list['models'][$name] as $e) {
            if (isset($e['large'])) {
                return $e['large']['over'];
            }
        }
        return null;
    }

    /**
     * SQL-Ausdruck der Preisklasse je Zeile von requests (Alias r). LARGE steht nur bei Modellen mit einer Grenze: Bei den
     * anderen ändert die Größe nichts am Preis, und die Summen sollen nicht danach zerfallen.
     */
    public function classSql(): string
    {
        $sql = "(case when r.extra is null then 0 else (json_extract(r.extra, '$.speed') is 'fast') * " . self::FAST
            . " + (json_extract(r.extra, '$.inference_geo') is 'us') * " . self::US
            . " + (json_extract(r.extra, '$.service_tier') is 'batch') * " . self::BATCH . ' end)';
        $size = '(coalesce(r.input, 0) + coalesce(r.cache_create, 0) + coalesce(r.cache_read, 0))';
        $when = '';
        foreach ($this->thresholds() as $name => $over) {
            // Beide Namensschemata; das Muster darf zu viel treffen (Datum, Vorsatz, spätere Nebenversion), denn ohne Preis
            // für große Anfragen bleibt das Bit ohne Wirkung. „_“ steht für „-“ oder „.“ in der Version.
            preg_match('/^claude-([a-z]+)-(\d+)(?:-(\d+))?\z/', $name, $m);
            $v = $m[2] . (isset($m[3]) ? '_' . $m[3] : '');
            $when .= " when r.model like '%claude-{$m[1]}-$v%' or r.model like '%claude-$v-{$m[1]}%' then ($size > $over) * " . self::LARGE;
        }
        return $when === '' ? $sql : "($sql + case$when else 0 end)";
    }
}
