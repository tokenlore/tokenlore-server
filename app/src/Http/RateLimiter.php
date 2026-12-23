<?php

declare(strict_types=1);

namespace Tokenlore\Http;

// Interface for rate limiting; implementation: RateLimit\Limiter (token bucket in SQLite).
interface RateLimiter
{
    /** true: the request may pass; it consumes a token from the bucket while doing so. */
    public function allow(string $bucket, float $perSecond, int $burst): bool;

    /** true: the bucket currently has a token; consumes nothing and creates nothing. */
    public function peek(string $bucket, float $perSecond, int $burst): bool;
}
