<?php

declare(strict_types=1);

namespace Tokenlore\Stats;

// Price list (app/prices.php) and price per token for the costs (Costs). Computes in whole trillionths of a dollar (UNIT),
// so that totals over days, models and token kinds add up exactly and the order of adding changes nothing;
// every price in the list times every factor is a whole number in it (checked in PricesTest).
//
// What determines the price of a request besides model and day is in its price class as a sum of bits (classSql).
// The totals per quarter hour (Summaries) separate by it; almost all requests have class 0.
final class Prices
{
    /** Units per dollar. */
    public const UNIT = 1_000_000_000_000;

    /** Bits of the price class. */
    public const FAST = 1;
    public const US = 2;
    public const BATCH = 4;
    public const LARGE = 8;

    /** Token kinds with their own price, in the order of token in the list. */
    public const RATES = ['input', 'write_5m', 'write_1h', 'cache_read', 'output'];

    private static ?self $default = null;

    /** @var array<string,array<string,int>|null> prices per token, per model, day and class */
    private array $cache = [];

    /** @param array<string,mixed> $list structure like app/prices.php */
    public function __construct(private readonly array $list)
    {
    }

    /** The bundled list. */
    public static function load(): self
    {
        return self::$default ??= new self(require dirname(__DIR__, 2) . '/prices.php');
    }

    /** Whether the model is from Anthropic: claude-…, also behind a prefix with a dot (us.anthropic.claude-…). */
    public static function isClaude(string $model): bool
    {
        return preg_match('/^(?:[A-Za-z0-9_-]+\.)*claude-/', $model) === 1;
    }

    /**
     * Uniform name of a Claude model: claude-<family>-<major>[-<minor>], without prefix, date and version suffix, also from
     * the old scheme (claude-3-5-haiku-20241022). If the name fits no scheme: the name without the prefix.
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
        // claude-opus-4-0 is another name for claude-opus-4.
        return "claude-$family-$major" . ((int) $minor === 0 ? '' : '-' . $minor);
    }

    /** Whether the list knows the model (name()). */
    public function knows(string $name): bool
    {
        return isset($this->list['models'][$name]);
    }

    /** Day of the last check (YYYY-MM-DD). */
    public function checked(): string
    {
        return $this->list['checked'];
    }

    /** Price of a web search in units. */
    public function search(): int
    {
        return (int) round($this->list['web_search'] * self::UNIT);
    }

    /**
     * Prices per token in units (keys RATES) for the model (name()) on the day $day (YYYY-MM-DD, UTC) in the
     * price class $class; null without a price. "fast" without a fast price and "us" before version us.from_version: normal price.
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

    /** @return array<string,mixed> entry that applies on the day; before the first known price the first one */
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

    /** Which prices of the model (token, fast, large) apply to the class on the day; the model must be in the list. */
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
     * Prices of an entry per million tokens in dollars, without factors.
     *
     * @param array<string,mixed> $entry
     * @param string $kind token, fast or large
     * @return array<string,float>
     */
    private static function table(array $entry, string $kind): array
    {
        $base = array_combine(self::RATES, array_map('floatval', $kind === 'large' ? $entry['large']['token'] : $entry['token']));
        if ($kind !== 'fast') {
            return $base;
        }
        [$in, $out] = array_map('floatval', $entry['fast']);
        // Rounded to 1e-9 dollars: only evens out the calculation error of the floating-point numbers.
        $cache = static fn(string $k): float => round($in * $base[$k] / $base['input'], 9);
        return ['input' => $in, 'write_5m' => $cache('write_5m'), 'write_1h' => $cache('write_1h'), 'cache_read' => $cache('cache_read'), 'output' => $out];
    }

    /**
     * Days (YYYY-MM-DD, UTC) on which any price changes, ascending; the first price of a model does not count,
     * it applies before that too.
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
     * Prices for display (dollars per million tokens) for the models and kinds that occurred, as far as they applied between the
     * days $first and $last (YYYY-MM-DD, UTC, both inclusive). If a price changes in this time, each is there with its
     * from; otherwise from is null. Where an entry does not have the price for fast or large, the normal one applies as in kind():
     * if such a price begins or ends in this time, that is a change too. If it did not apply in it at all, the kind is missing.
     *
     * @param array<string,list<string>> $used model (name()) => kinds (token, fast, large)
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
                    // An entry that changes only another kind is not a new price for this one.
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
     * Rules for the response: price per search and factors.
     *
     * @return array{web_search: float, us_factor: float, us_from_version: string, batch_factor: float}
     */
    public function rules(): array
    {
        return ['web_search' => (float) $this->list['web_search'], 'us_factor' => (float) $this->list['us']['factor'],
            'us_from_version' => $this->list['us']['from_version'], 'batch_factor' => (float) $this->list['batch']];
    }

    /**
     * Limits for large requests per model. They are baked into the totals (classSql); from them Summaries::stamp recognizes that
     * the totals have to be recomputed.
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
     * SQL expression of the price class per row of requests (alias r). LARGE is only there for models with a limit: for the
     * others the size changes nothing about the price, and the totals should not split by it.
     */
    public function classSql(): string
    {
        $sql = "(case when r.extra is null then 0 else (json_extract(r.extra, '$.speed') is 'fast') * " . self::FAST
            . " + (json_extract(r.extra, '$.inference_geo') is 'us') * " . self::US
            . " + (json_extract(r.extra, '$.service_tier') is 'batch') * " . self::BATCH . ' end)';
        $size = '(coalesce(r.input, 0) + coalesce(r.cache_create, 0) + coalesce(r.cache_read, 0))';
        $when = '';
        foreach ($this->thresholds() as $name => $over) {
            // Both naming schemes; the pattern may match too much (date, prefix, later minor version), because without a price
            // for large requests the bit has no effect. "_" stands for "-" or "." in the version.
            preg_match('/^claude-([a-z]+)-(\d+)(?:-(\d+))?\z/', $name, $m);
            $v = $m[2] . (isset($m[3]) ? '_' . $m[3] : '');
            $when .= " when r.model like '%claude-{$m[1]}-$v%' or r.model like '%claude-$v-{$m[1]}%' then ($size > $over) * " . self::LARGE;
        }
        return $when === '' ? $sql : "($sql + case$when else 0 end)";
    }
}
