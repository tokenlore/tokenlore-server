<?php

declare(strict_types=1);

namespace Tokenlore\Email;

// Eine Grenze für Code-Mails ist erreicht (CodeQuota); $retryAfter: Sekunden bis zum nächsten freien Platz, mindestens 1.
final class CodeLimit extends \RuntimeException
{
    public readonly int $retryAfter;

    public function __construct(int $retryAfter)
    {
        $this->retryAfter = max(1, $retryAfter);
        parent::__construct('Code mail limit reached');
    }
}
