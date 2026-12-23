<?php

declare(strict_types=1);

namespace Tokenlore\Ingest;

// Device or key was blocked (or does not belong to the user) before the batch was stored (ErrDeviceRevoked).
final class DeviceRevoked extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Device revoked');
    }
}
