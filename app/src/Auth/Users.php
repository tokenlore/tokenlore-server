<?php

declare(strict_types=1);

namespace Tokenlore\Auth;

use Closure;
use PDO;
use PDOException;
use Tokenlore\Db\Database;

// Accounts with roles (admin, member) and block (disabled_at), like internal/auth/users.go plus roles.
// Errors come as AuthError. Changing roles (transfer) and protecting the admin from being blocked is done by Team\Members;
// the database allows at most one admin (index users_one_admin).
final class Users
{
    /** Minimum length in characters (not bytes). */
    public const MIN_PASSWORD_LEN = 12;

    public const ROLES = ['admin', 'member'];

    private const NAME_PATTERN = '/^[a-z0-9._-]{3,32}\z/';

    private readonly Closure $clock;

    /** @param (callable(): int)|null $clock Unix seconds for disabled_at (default: time()) */
    public function __construct(private readonly Database $db, ?callable $clock = null)
    {
        $this->clock = $clock === null ? time(...) : Closure::fromCallable($clock);
    }

    /** Creates the user and the default settings in one transaction and returns the ID. */
    public function create(string $username, string $pw, string $role = 'member'): int
    {
        self::checkName($username);
        self::checkRole($role);
        self::checkLength($pw);
        $hash = Password::hash($pw);
        return $this->db->tx(static fn(PDO $pdo): int => self::insert($pdo, $username, $hash, $role));
    }

    /**
     * Creates the user and the default settings inside a running transaction (name and role already checked, $hash
     * from Password::hash) and returns the ID. Errors: USERNAME_TAKEN; the caller rolls back (Database::tx).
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
     * Sets the username of $id inside a running transaction (name already checked with checkName). Errors:
     * USERNAME_TAKEN, UNKNOWN_USER; the caller rolls back (Database::tx). Everything else is tied to the ID and stays.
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

    /** Runs a statement that writes users.username; an already taken name becomes USERNAME_TAKEN. */
    private static function executeNamed(\PDOStatement $st): void
    {
        try {
            $st->execute();
        } catch (PDOException $e) {
            // SQLITE_CONSTRAINT (19) for the unique name.
            if (($e->errorInfo[1] ?? null) === 19 && str_contains($e->getMessage(), 'users.username')) {
                throw AuthError::of(AuthError::USERNAME_TAKEN);
            }
            throw $e;
        }
    }

    /** Throws INVALID_USERNAME if $username does not match the name rules (3–32 characters a-z, 0-9, dot, _ and -). */
    public static function checkName(string $username): void
    {
        if (!preg_match(self::NAME_PATTERN, $username)) {
            throw AuthError::of(AuthError::INVALID_USERNAME);
        }
    }

    /**
     * Condition and value with which an account is found for the "Benutzername oder E-Mail" input (sign-in,
     * emergency access): with "@" it is an address, because usernames never contain one (NAME_PATTERN). The address
     * counts without regard to upper and lower case and without whitespace at the edges; only users.email, never
     * email_pending (a new address is only valid after the code). The username stays exact.
     *
     * @return array{0:string,1:string} SQL condition with one placeholder and the value for it
     */
    public static function loginMatch(string $login): array
    {
        return str_contains($login, '@') ? ['email = ? collate nocase', trim($login)] : ['username = ?', $login];
    }

    /**
     * email: address of the account (confirmed or set by the admin), email_pending: the user's own new address to which a code
     * is on the way (Email\Addresses).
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

    /** Blocks the account and ends all its sessions; blocking again keeps the first point in time. */
    public function disable(int $id): void
    {
        $this->updateAndEndSessions($id, 'update users set disabled_at = coalesce(disabled_at, ?) where id = ?', [($this->clock)(), $id]);
    }

    public function enable(int $id): void
    {
        $this->update('update users set disabled_at = null where id = ?', [$id]);
    }

    /** Throws PASSWORD_TOO_SHORT if $pw is shorter than MIN_PASSWORD_LEN characters. */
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
     * Changes the row of user $id via $sql and deletes their sessions in the same transaction.
     * Unknown user: UNKNOWN_USER, everything stays as it was (Database::tx rolls back).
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
