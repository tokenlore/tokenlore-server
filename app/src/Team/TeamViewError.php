<?php

declare(strict_types=1);

namespace Tokenlore\Team;

use Tokenlore\Http\ErrorCode;
use Tokenlore\Http\Response;

// An account has no "Team overview" switch (Team\TeamView): the admin always sees the team page, a blocked
// account only gets the switch back after it is unblocked. Handlers respond with 409; nothing is written then.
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
