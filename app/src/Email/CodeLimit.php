<?php

declare(strict_types=1);

namespace Tokenlore\Email;

// A limit for code mails is reached (CodeQuota); $retryAfter: seconds until the next free slot, at least 1.
final class CodeLimit extends \RuntimeException
{
    public readonly int $retryAfter;

    public function __construct(int $retryAfter)
    {
        $this->retryAfter = max(1, $retryAfter);
        parent::__construct('Code mail limit reached');
    }
}
