<?php

declare(strict_types=1);

namespace Tokenlore\Team;

use Tokenlore\Http\ErrorCode;
use Tokenlore\Http\Response;

// Ein Konto hat keinen Schalter „Team-Übersicht“ (Team\TeamView): der Admin sieht die Team-Seite immer, ein gesperrtes
// Konto bekommt den Schalter erst nach dem Entsperren zurück. Handler antworten mit 409; geschrieben ist dann nichts.
final class TeamViewError extends \RuntimeException
{
    public const ADMIN = 'team_view_admin';
    public const DISABLED = 'team_view_disabled';

    public function __construct(public readonly string $reason)
    {
        parent::__construct(ErrorCode::message($reason));
    }

    public function response(int $status): Response
    {
        return ErrorCode::response($status, $this->reason);
    }
}
