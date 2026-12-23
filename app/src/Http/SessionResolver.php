<?php

declare(strict_types=1);

namespace Tokenlore\Http;

// Interface for the session check; the implementation is provided by the session management (Task 5).
interface SessionResolver
{
    /**
     * Checks a session token (the format is already checked) at the point in time $now (Unix seconds).
     * null: unknown, expired, or account blocked. team_view: "Team overview" switch; if it is missing, off applies.
     *
     * @return array{uid:int,csrf:string,role:string,team_view?:bool}|null
     */
    public function user(string $token, int $now): ?array;
}
