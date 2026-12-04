<?php

declare(strict_types=1);

namespace Tokenlore\Auth;

use Closure;
use PDO;
use PDOException;
use Tokenlore\Db\Database;

// Konten mit Rollen (admin, member) und Sperre (disabled_at), wie internal/auth/users.go plus Rollen.
// Fehler kommen als AuthError. Rollen wechseln (Übergabe) und den Admin vor dem Sperren schützen tut Team\Members;
// die Datenbank lässt höchstens einen Admin zu (Index users_one_admin).
final class Users
{
    /** Mindestlänge in Zeichen (nicht Bytes). */
    public const MIN_PASSWORD_LEN = 12;

    public const ROLES = ['admin', 'member'];

    private const NAME_PATTERN = '/^[a-z0-9._-]{3,32}\z/';

    private readonly Closure $clock;

    /** @param (callable(): int)|null $clock Unix-Sekunden für disabled_at (Standard: time()) */
    public function __construct(private readonly Database $db, ?callable $clock = null)
    {
        $this->clock = $clock === null ? time(...) : Closure::fromCallable($clock);
    }

    /** Legt Nutzer und Standard-Einstellungen in einer Transaktion an und liefert die ID. */
    public function create(string $username, string $pw, string $role = 'member'): int
    {
        self::checkName($username);
        self::checkRole($role);
        self::checkLength($pw);
        $hash = Password::hash($pw);
        return $this->db->tx(static fn(PDO $pdo): int => self::insert($pdo, $username, $hash, $role));
    }

    /**
     * Legt in einer laufenden Transaktion Nutzer und Standard-Einstellungen an (Name und Rolle schon geprüft, $hash
     * aus Password::hash) und liefert die ID. Fehler: USERNAME_TAKEN; der Aufrufer rollt zurück (Database::tx).
     */
    public static function insert(PDO $pdo, string $username, string $hash, string $role = 'member'): int
    {
        $st = $pdo->prepare('insert into users (username, pw_hash, source_salt, role) values (?, ?, ?, ?)');
        $st->bindValue(1, $username);
        $st->bindValue(2, $hash);
        $st->bindValue(3, random_bytes(32), PDO::PARAM_LOB);
        $st->bindValue(4, $role);
        self::executeNamed($st);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare('insert into settings (user_id) values (?)')->execute([$id]);
        return $id;
    }

    /**
     * Setzt in einer laufenden Transaktion den Benutzernamen von $id (Name schon mit checkName geprüft). Fehler:
     * USERNAME_TAKEN, UNKNOWN_USER; der Aufrufer rollt zurück (Database::tx). Alles andere hängt an der ID und bleibt.
     */
    public static function rename(PDO $pdo, int $id, string $username): void
    {
        $st = $pdo->prepare('update users set username = ? where id = ?');
        $st->bindValue(1, $username);
        $st->bindValue(2, $id, PDO::PARAM_INT);
        self::executeNamed($st);
        if ($st->rowCount() === 0) {
            throw AuthError::of(AuthError::UNKNOWN_USER);
        }
    }

    /** Führt eine Anweisung aus, die users.username schreibt; ein schon vergebener Name wird USERNAME_TAKEN. */
    private static function executeNamed(\PDOStatement $st): void
    {
        try {
            $st->execute();
        } catch (PDOException $e) {
            // SQLITE_CONSTRAINT (19) beim eindeutigen Namen.
            if (($e->errorInfo[1] ?? null) === 19 && str_contains($e->getMessage(), 'users.username')) {
                throw AuthError::of(AuthError::USERNAME_TAKEN);
            }
            throw $e;
        }
    }

    /** Wirft INVALID_USERNAME, wenn $username nicht den Namensregeln entspricht (3–32 Zeichen a-z, 0-9, Punkt, _ und -). */
    public static function checkName(string $username): void
    {
        if (!preg_match(self::NAME_PATTERN, $username)) {
            throw AuthError::of(AuthError::INVALID_USERNAME);
        }
    }

    /**
     * Bedingung und Wert, mit denen ein Konto zur Eingabe „Benutzername oder E-Mail“ gefunden wird (Anmeldung,
     * Notfall-Zugang): Mit „@“ ist es eine Adresse, denn Benutzernamen enthalten nie eines (NAME_PATTERN). Die Adresse
     * zählt ohne Rücksicht auf Groß- und Kleinschreibung und ohne Leerraum am Rand; nur users.email, nie
     * email_pending (eine neue Adresse gilt erst nach dem Code). Der Benutzername bleibt exakt.
     *
     * @return array{0:string,1:string} SQL-Bedingung mit einem Platzhalter und der Wert dafür
     */
    public static function loginMatch(string $login): array
    {
        return str_contains($login, '@') ? ['email = ? collate nocase', trim($login)] : ['username = ?', $login];
    }

    /**
     * email: Adresse des Kontos (bestätigt oder vom Admin gesetzt), email_pending: neue eigene Adresse, an die ein Code
     * unterwegs ist (Email\Addresses).
     *
     * @return array{id:int,username:string,role:string,disabled_at:?int,created_at:int,email:?string,email_confirmed:bool,email_pending:?string}|null
     */
    public function byId(int $id): ?array
    {
        $st = $this->db->pdo()->prepare('select id, username, role, disabled_at, created_at, email, email_confirmed, email_pending
            from users where id = ?');
        $st->execute([$id]);
        $row = $st->fetch();
        if ($row === false) {
            return null;
        }
        return [
            'id' => (int) $row['id'],
            'username' => (string) $row['username'],
            'role' => (string) $row['role'],
            'disabled_at' => $row['disabled_at'] === null ? null : (int) $row['disabled_at'],
            'created_at' => (int) $row['created_at'],
            'email' => $row['email'] === null ? null : (string) $row['email'],
            'email_confirmed' => (int) $row['email_confirmed'] === 1,
            'email_pending' => $row['email_pending'] === null ? null : (string) $row['email_pending'],
        ];
    }

    /** Sperrt das Konto und beendet alle seine Sitzungen; ein erneutes Sperren behält den ersten Zeitpunkt. */
    public function disable(int $id): void
    {
        $this->updateAndEndSessions($id, 'update users set disabled_at = coalesce(disabled_at, ?) where id = ?', [($this->clock)(), $id]);
    }

    public function enable(int $id): void
    {
        $this->update('update users set disabled_at = null where id = ?', [$id]);
    }

    /** Wirft PASSWORD_TOO_SHORT, wenn $pw kürzer als MIN_PASSWORD_LEN Zeichen ist. */
    public static function checkLength(string $pw): void
    {
        if (mb_strlen($pw, 'UTF-8') < self::MIN_PASSWORD_LEN) {
            throw AuthError::of(AuthError::PASSWORD_TOO_SHORT);
        }
    }

    private static function checkRole(string $role): void
    {
        if (!in_array($role, self::ROLES, true)) {
            throw AuthError::of(AuthError::INVALID_ROLE);
        }
    }

    /**
     * Ändert die Zeile des Nutzers $id per $sql und löscht in derselben Transaktion seine Sitzungen.
     * Unbekannter Nutzer: UNKNOWN_USER, es bleibt alles, wie es war (Database::tx rollt zurück).
     *
     * @param list<int|string> $args
     */
    private function updateAndEndSessions(int $id, string $sql, array $args): void
    {
        $this->db->tx(static function (PDO $pdo) use ($id, $sql, $args): void {
            $st = $pdo->prepare($sql);
            $st->execute($args);
            if ($st->rowCount() === 0) {
                throw AuthError::of(AuthError::UNKNOWN_USER);
            }
            $pdo->prepare('delete from web_sessions where user_id = ?')->execute([$id]);
        });
    }

    /** @param list<int|string> $args */
    private function update(string $sql, array $args): void
    {
        $st = $this->db->pdo()->prepare($sql);
        $st->execute($args);
        if ($st->rowCount() === 0) {
            throw AuthError::of(AuthError::UNKNOWN_USER);
        }
    }
}
