<?php

declare(strict_types=1);

namespace Tokenlore\Team;

use PDO;
use Tokenlore\Auth\AuthError;
use Tokenlore\Db\Database;

// "Team overview" switch per member (column users.team_view, migration 0011): when on, the member sees the team page
// via /api/team/* (Handlers\TeamHandlers), read-only. Only non-blocked members have the switch; the admin
// always sees the team page, blocked accounts keep their stored value until they are unblocked. Blocking,
// unblocking and handing over the admin role (Members) leave the value unchanged. A change takes effect with the
// next request: Auth\Sessions::user reads the value fresh on every request.
final class TeamView
{
    public function __construct(private readonly Database $db)
    {
    }

    /** Turns a member on or off. Errors: AuthError UNKNOWN_USER; TeamViewError ADMIN, DISABLED. */
    public function set(int $id, bool $on): void
    {
        $this->db->tx(static function (PDO $pdo) use ($id, $on): void {
            $st = $pdo->prepare('select role, disabled_at from users where id = ?');
            $st->execute([$id]);
            $row = $st->fetch();
            $st->closeCursor();
            if ($row === false) {
                throw AuthError::of(AuthError::UNKNOWN_USER);
            }
            if ($row['role'] === 'admin') {
                throw new TeamViewError(TeamViewError::ADMIN);
            }
            if ($row['disabled_at'] !== null) {
                throw new TeamViewError(TeamViewError::DISABLED);
            }
            $pdo->prepare('update users set team_view = ? where id = ?')->execute([$on ? 1 : 0, $id]);
        });
    }

    /** "All on" and "All off": all non-blocked members at once; admin and blocked accounts stay as they are. */
    public function setAll(bool $on): void
    {
        $this->db->pdo()->prepare("update users set team_view = ? where role = 'member' and disabled_at is null")->execute([$on ? 1 : 0]);
    }
}
