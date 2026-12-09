<?php

declare(strict_types=1);

namespace Tokenlore\Team;

use PDO;
use Tokenlore\Auth\AuthError;
use Tokenlore\Db\Database;

// Schalter „Team-Übersicht“ je Mitglied (Spalte users.team_view, Umstellung 0011): an sieht das Mitglied die Team-Seite
// über /api/team/* (Handlers\TeamHandlers), nur lesend. Den Schalter haben nur nicht gesperrte Mitglieder; der Admin
// sieht die Team-Seite immer, gesperrte Konten behalten ihren gespeicherten Wert, bis sie entsperrt sind. Sperren,
// Entsperren und die Übergabe der Admin-Rolle (Members) lassen den Wert stehen. Wirksam wird eine Änderung mit der
// nächsten Anfrage: Auth\Sessions::user liest den Wert bei jeder Anfrage frisch.
final class TeamView
{
    public function __construct(private readonly Database $db)
    {
    }

    /** Schaltet ein Mitglied an oder aus. Fehler: AuthError UNKNOWN_USER; TeamViewError ADMIN, DISABLED. */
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

    /** „Alle an“ und „Alle aus“: alle nicht gesperrten Mitglieder auf einmal; Admin und gesperrte Konten bleiben. */
    public function setAll(bool $on): void
    {
        $this->db->pdo()->prepare("update users set team_view = ? where role = 'member' and disabled_at is null")->execute([$on ? 1 : 0]);
    }
}
