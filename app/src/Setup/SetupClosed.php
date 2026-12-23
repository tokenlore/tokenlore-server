<?php

declare(strict_types=1);

namespace Tokenlore\Setup;

// Setup is already finished (there is an account); it cannot be run once more.
final class SetupClosed extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Setup is already complete.');
    }
}
