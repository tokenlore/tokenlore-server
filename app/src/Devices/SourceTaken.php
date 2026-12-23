<?php

declare(strict_types=1);

namespace Tokenlore\Devices;

// The pairing code is for an existing device, but the identifier of the computer (device_source) belongs to another
// device of the same user. Answer 409 {"error":"source_taken"}; nothing is changed.
final class SourceTaken extends \RuntimeException
{
    /** @param int $userId user of the code (for the security log) */
    public function __construct(public readonly int $userId)
    {
        parent::__construct('source_taken');
    }
}
