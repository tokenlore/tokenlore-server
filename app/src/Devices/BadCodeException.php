<?php

declare(strict_types=1);

namespace Tokenlore\Devices;

// Wrong, expired, used or exhausted-by-failed-attempts pairing code (not distinguishable).
final class BadCodeException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Invalid code');
    }
}
