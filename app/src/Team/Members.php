<?php

declare(strict_types=1);

namespace Tokenlore\Team;

use PDO;
use Tokenlore\Auth\AuthError;
use Tokenlore\Db\Database;
use Tokenlore\Email\Codes;

// Member list and the changes that touch "exactly one admin": handing over the role and blocking. The database
// allows at most one admin (index users_one_admin, migration 0007); that at least one remains is ensured by
// this code: blocking never affects the admin, and the handover demotes and promotes in one transaction. Whoever is
// blocked loses their emailed codes in the same transaction (Email\Codes::drop). Unblocking is done by Users; accounts
// are created via invitations (Links).
final class Members
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * All accounts for management, by ID. devices counts the devices that were not revoked, last_seen_at is
     * the last data delivery of any device, password_reset_at the last password reset (earlier via
     * link from the admin, today via code from "Passwort vergessen?").
     * email: the address of the account (confirmed or set by the admin), email_confirmed: whether confirmed.
     * team_view: the stored "Team-Übersicht" switch (TeamView); has no effect for the admin.
     * Times as RFC 3339 in UTC.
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
     * Name list of the team page for members with team overview: all accounts by ID, including blocked ones (their
     * numbers are in the sum), only ID and username; role, block, addresses and devices do not belong in it.
     *
     * @return list<array{id:int,username:string}>
     */
    public function names(): array
    {
        return array_map(static fn(array $row): array => ['id' => (int) $row['id'], 'username' => (string) $row['username']],
            $this->db->pdo()->query('select id, username from users order by id')->fetchAll());
    }

    /** @return list<int> all accounts (including blocked ones), for the team sum */
    public function ids(): array
    {
        return array_map('intval', $this->db->pdo()->query('select id from users order by id')->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Hands over the admin role from $from to $to: afterwards $to is admin and $from is a member, in one transaction
     * (never zero or two admins). $username must be exactly the username of $to (confirmation). The sessions stay:
     * the middleware reads the role fresh on every request.
     * Errors: AdminRuleError NOT_ADMIN, TARGET_IS_ADMIN, TARGET_DISABLED, NAME_MISMATCH; AuthError UNKNOWN_USER.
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
            // Demote first, then promote: the index users_one_admin checks each statement individually.
            $pdo->prepare("update users set role = 'member' where id = ?")->execute([$from]);
            $pdo->prepare("update users set role = 'admin' where id = ?")->execute([$to]);
        });
    }

    /**
     * Blocks the account, ends its sessions and deletes its emailed codes (Email\Codes); blocking again
     * keeps the first point in time. Errors: AuthError UNKNOWN_USER, AdminRuleError ADMIN_PROTECTED for the admin.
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

    /** Unix seconds as RFC 3339 in UTC (2026-10-25T08:00:00Z). */
    public static function iso(int $sec): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $sec);
    }
}
