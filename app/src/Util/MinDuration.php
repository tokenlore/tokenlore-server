<?php

declare(strict_types=1);

namespace Tokenlore\Util;

use Closure;

// Feste Mindestdauer für eine Arbeit, deren Laufzeit sonst etwas verriete (etwa ob zu einer Adresse ein Code offen ist):
// Ist sie schneller fertig, wartet run den Rest, auch wenn sie mit einer Ausnahme endet. Grenze: Dauert die Arbeit
// länger als die Mindestdauer, bleibt ihr Unterschied sichtbar; die Dauer muss also deutlich über der üblichen liegen.
final class MinDuration
{
    private readonly Closure $now;
    private readonly Closure $sleep;

    /**
     * @param (callable(): float)|null $now   Sekunden (Standard: microtime(true))
     * @param (callable(float): void)|null $sleep wartet so viele Sekunden (Standard: usleep)
     */
    public function __construct(private readonly float $seconds, ?callable $now = null, ?callable $sleep = null)
    {
        $this->now = $now === null ? static fn(): float => microtime(true) : Closure::fromCallable($now);
        $this->sleep = $sleep === null
            ? static function (float $s): void {
                usleep((int) round($s * 1_000_000));
            }
            : Closure::fromCallable($sleep);
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public function run(callable $work): mixed
    {
        $start = ($this->now)();
        try {
            return $work();
        } finally {
            $left = $this->seconds - (($this->now)() - $start);
            if ($left > 0) {
                ($this->sleep)($left);
            }
        }
    }
}
