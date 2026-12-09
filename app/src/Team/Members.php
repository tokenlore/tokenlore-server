<?php

declare(strict_types=1);

namespace Tokenlore\Team;

use PDO;
use Tokenlore\Auth\AuthError;
use Tokenlore\Db\Database;
use Tokenlore\Email\Codes;

// Mitgliederliste und die Änderungen, die „genau ein Admin“ berühren: Rolle übergeben und sperren. Die Datenbank
// lässt höchstens einen Admin zu (Index users_one_admin, Umstellung 0007); dass es mindestens einer bleibt, sichert
// dieser Code: Sperren trifft den Admin nie, und die Übergabe stuft in einer Transaktion herab und hoch. Wer gesperrt
// wird, verliert in derselben Transaktion seine Codes per Mail (Email\Codes::drop). Entsperren macht Users; Konten
// entstehen über Einladungen (Links).
final class Members
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Alle Konten für die Verwaltung, nach ID. devices zählt die nicht widerrufenen Geräte, last_seen_at ist
     * die letzte Datenlieferung irgendeines Geräts, password_reset_at das letzte Zurücksetzen des Passworts (früher per
     * Link vom Admin, heute per Code aus „Passwort vergessen?“).
     * email: die Adresse des Kontos (bestätigt oder vom Admin gesetzt), email_confirmed: ob bestätigt.
     * team_view: der gespeicherte Schalter „Team-Übersicht“ (TeamView); beim Admin ohne Wirkung.
     * Zeiten als RFC 3339 in UTC.
     *
     * @return list<array{id:int,username:string,role:string,disabled:bool,created_at:string,devices:int,last_seen_at:?string,password_reset_at:?string,email:?string,email_confirmed:bool,team_view:bool}>
     */
    public function list(): array
    {
        $rows = $this->db->pdo()->query('select u.id, u.username, u.role, u.disabled_at, u.created_at, u.password_reset_at, u.email, u.email_confirmed, u.team_view,
                (select count(*) from devices d where d.user_id = u.id and d.revoked_at is null) as devices,
                (select max(d.last_seen_at) from devices d where d.user_id = u.id) as last_seen_at
            from users u order by u.id')->fetchAll();
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'username' => (string) $row['username'],
                'role' => (string) $row['role'],
                'disabled' => $row['disabled_at'] !== null,
                'created_at' => self::iso((int) $row['created_at']),
                'devices' => (int) $row['devices'],
                'last_seen_at' => $row['last_seen_at'] === null ? null : self::iso((int) $row['last_seen_at']),
                'password_reset_at' => $row['password_reset_at'] === null ? null : self::iso((int) $row['password_reset_at']),
                'email' => $row['email'] === null ? null : (string) $row['email'],
                'email_confirmed' => (int) $row['email_confirmed'] === 1,
                'team_view' => (int) $row['team_view'] === 1,
            ];
        }
        return $out;
    }

    public function exists(int $id): bool
    {
        $st = $this->db->pdo()->prepare('select 1 from users where id = ?');
        $st->execute([$id]);
        return $st->fetchColumn() !== false;
    }

    /**
     * Namensliste der Team-Seite für Mitglieder mit Team-Übersicht: alle Konten nach ID, auch gesperrte (ihre Zahlen
     * stehen in der Summe), nur ID und Benutzername; Rolle, Sperre, Adressen und Geräte gehören nicht hinein.
     *
     * @return list<array{id:int,username:string}>
     */
    public function names(): array
    {
        return array_map(static fn(array $row): array => ['id' => (int) $row['id'], 'username' => (string) $row['username']],
            $this->db->pdo()->query('select id, username from users order by id')->fetchAll());
    }

    /** @return list<int> alle Konten (auch gesperrte), für die Team-Summe */
    public function ids(): array
    {
        return array_map('intval', $this->db->pdo()->query('select id from users order by id')->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Übergibt die Admin-Rolle von $from an $to: danach ist $to Admin und $from Mitglied, in einer Transaktion (nie
     * null oder zwei Admins). $username muss genau der Benutzername von $to sein (Bestätigung). Die Sitzungen bleiben:
     * die Rolle liest die Middleware bei jeder Anfrage neu.
     * Fehler: AdminRuleError NOT_ADMIN, TARGET_IS_ADMIN, TARGET_DISABLED, NAME_MISMATCH; AuthError UNKNOWN_USER.
     */
    public function transfer(int $from, int $to, string $username): void
    {
        $this->db->tx(static function (PDO $pdo) use ($from, $to, $username): void {
            $st = $pdo->prepare('select role from users where id = ?');
            $st->execute([$from]);
            if ($st->fetchColumn() !== 'admin') {
                throw new AdminRuleError(AdminRuleError::NOT_ADMIN);
            }
            $st = $pdo->prepare('select username, role, disabled_at from users where id = ?');
            $st->execute([$to]);
            $target = $st->fetch();
            $st->closeCursor();
            if ($target === false) {
                throw AuthError::of(AuthError::UNKNOWN_USER);
            }
            if ($target['role'] === 'admin') {
                throw new AdminRuleError(AdminRuleError::TARGET_IS_ADMIN);
            }
            if ($target['disabled_at'] !== null) {
                throw new AdminRuleError(AdminRuleError::TARGET_DISABLED);
            }
            if ($target['username'] !== $username) {
                throw new AdminRuleError(AdminRuleError::NAME_MISMATCH);
            }
            // Erst herab, dann hoch: der Index users_one_admin prüft jede Anweisung einzeln.
            $pdo->prepare("update users set role = 'member' where id = ?")->execute([$from]);
            $pdo->prepare("update users set role = 'admin' where id = ?")->execute([$to]);
        });
    }

    /**
     * Sperrt das Konto, beendet seine Sitzungen und löscht seine Codes per Mail (Email\Codes); ein erneutes Sperren
     * behält den ersten Zeitpunkt. Fehler: AuthError UNKNOWN_USER, AdminRuleError ADMIN_PROTECTED beim Admin.
     */
    public function disable(int $id, ?int $now = null): void
    {
        $now ??= time();
        $this->db->tx(static function (PDO $pdo) use ($id, $now): void {
            $st = $pdo->prepare('select role from users where id = ?');
            $st->execute([$id]);
            $role = $st->fetchColumn();
            if ($role === false) {
                throw AuthError::of(AuthError::UNKNOWN_USER);
            }
            if ($role === 'admin') {
                throw new AdminRuleError(AdminRuleError::ADMIN_PROTECTED);
            }
            $pdo->prepare('update users set disabled_at = coalesce(disabled_at, ?) where id = ?')->execute([$now, $id]);
            $pdo->prepare('delete from web_sessions where user_id = ?')->execute([$id]);
            Codes::drop($pdo, $id);
        });
    }

    /** Unix-Sekunden als RFC 3339 in UTC (2026-10-25T08:00:00Z). */
    public static function iso(int $sec): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $sec);
    }
}
