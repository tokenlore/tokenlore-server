<?php

declare(strict_types=1);

namespace Tokenlore\Util;

use Closure;

// Fixed minimum duration for a task whose runtime would otherwise reveal something (such as whether a code is open
// for an address): If it finishes faster, run waits out the rest, even if it ends with an exception. Limit: if the task
// takes longer than the minimum duration, its difference stays visible; the duration must be well above the usual one.
final class MinDuration
{
    private readonly Closure $now;
    private readonly Closure $sleep;

    /**
     * @param (callable(): float)|null $now   seconds (default: microtime(true))
     * @param (callable(float): void)|null $sleep waits that many seconds (default: usleep)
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
