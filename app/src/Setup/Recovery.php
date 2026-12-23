<?php

declare(strict_types=1);

namespace Tokenlore\Setup;

use Closure;
use PDO;
use Tokenlore\Auth\AuthError;
use Tokenlore\Auth\Password;
use Tokenlore\Auth\Users;
use Tokenlore\Config\Paths;
use Tokenlore\Db\Database;

// Emergency access, when no admin can get in anymore. start() issues a one-time code (only sha256(code)
// is stored in the database). Whoever can put files in the data folder (FTP) puts the code there as reset-admin.txt;
// only then does finish() set the password of an account, make it an admin and unlock it.
//
// Owning the data folder is the actual proof, the code ties the file to exactly this operation:
// a file left behind is of no use to a stranger, because they do not know the code, and a code they
// got themselves they cannot put into the data folder. Code and file are valid for at most TTL seconds.
final class Recovery
{
    public const FILE = 'reset-admin.txt';
    public const TTL = 3600;
    /** At most this many valid codes (protection of the table). */
    public const MAX_CODES = 1000;
    /**
     * Only a code older than this many seconds may give way to a new one, when MAX_CODES is reached.
     * Otherwise a flood of start calls (spread over many IPs) would displace the code of the authorized person; now
     * they get 429 (RecoveryBusy), and the fresh code stays valid.
     */
    public const MIN_AGE = 600;
    /** 24 random bytes base64url: 32 characters. */
    private const CODE_PATTERN = '/^[A-Za-z0-9_-]{32}\z/';

    private readonly Closure $clock;

    /** @param (callable(): int)|null $clock Unix seconds (default: time()) */
    public function __construct(private readonly Database $db, private readonly Paths $paths, ?callable $clock = null)
    {
        $this->clock = $clock === null ? time(...) : Closure::fromCallable($clock);
    }

    /**
     * Issues a new code. Older codes stay valid: a stranger who calls start does not invalidate the code
     * of the authorized person. If MAX_CODES valid codes are already there, the oldest gives way to a new one only
     * if it is older than MIN_AGE seconds; otherwise RecoveryBusy (nothing is deleted or created).
     *
     * @return array{code:string,expires_at:int}
     */
    public function start(): array
    {
        $now = ($this->clock)();
        $code = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
        $expires = $now + self::TTL;
        $retry = $this->db->tx(static function (PDO $pdo) use ($code, $expires, $now): ?int {
            $del = $pdo->prepare('delete from recovery_codes where expires_at <= ?');
            $del->bindValue(1, $now, PDO::PARAM_INT);
            $del->execute();

            $count = (int) $pdo->query('select count(*) from recovery_codes')->fetchColumn();
            if ($count >= self::MAX_CODES) {
                // A code came into being at expires_at - TTL; "older than MIN_AGE" therefore means expires_at < now - MIN_AGE + TTL.
                $oldEnough = $now - self::MIN_AGE + self::TTL;
                $need = $count - self::MAX_CODES + 1;
                $st = $pdo->prepare('select count(*) from recovery_codes where expires_at < ?');
                $st->bindValue(1, $oldEnough, PDO::PARAM_INT);
                $st->execute();
                if ((int) $st->fetchColumn() < $need) {
                    // Full with fresh codes: displace nothing. The oldest becomes free in (age until MIN_AGE + 1).
                    $oldest = (int) $pdo->query('select min(expires_at) from recovery_codes')->fetchColumn();
                    return max(1, $oldest - self::TTL + self::MIN_AGE + 1 - $now);
                }
                $evict = $pdo->prepare(
                    'delete from recovery_codes where code_hash in'
                    . ' (select code_hash from recovery_codes where expires_at < :old order by expires_at, code_hash limit :n)',
                );
                $evict->bindValue(':old', $oldEnough, PDO::PARAM_INT);
                $evict->bindValue(':n', $need, PDO::PARAM_INT);
                $evict->execute();
            }

            $ins = $pdo->prepare('insert into recovery_codes (code_hash, expires_at) values (?, ?)');
            $ins->bindValue(1, self::hash($code), PDO::PARAM_LOB);
            $ins->bindValue(2, $expires, PDO::PARAM_INT);
            $ins->execute();
            return null;
        });
        if ($retry !== null) {
            throw new RecoveryBusy($retry);
        }
        $this->removeIfStale($now);
        return ['code' => $code, 'expires_at' => $expires];
    }

    /**
     * "Check file": is the file with exactly this code in the data folder, and is the code still valid? Otherwise
     * RecoveryDenied, without telling whether no file is there at all. Uses up neither code nor file; finish checks
     * both once more on submission. Does not ask about any account and therefore reveals nothing about accounts.
     */
    public function check(string $code): void
    {
        $now = ($this->clock)();
        if (!$this->proofValid($code, $now)) {
            throw new RecoveryDenied();
        }
    }

    /**
     * Finishes the operation: sets the password of $username (user name or email address, Users::loginMatch), makes the account the only admin (the previous
     * admin becomes a member and keeps its sessions), unlocks it (also the block after failed attempts), ends all
     * its sessions and deletes all emergency codes and the file.
     * Errors: AuthError PASSWORD_TOO_SHORT (first, reveals nothing), RecoveryDenied, AuthError UNKNOWN_USER (only
     * after file and code have passed the check, otherwise it would be an oracle for user names).
     * A wrong code changes nothing: neither the stored code nor the file are used up.
     *
     * Returns the account: ID (for the security log), user name and address (users.email, with which you can
     * also sign in; never email_pending, null without an address), so the page can name who is admin now instead of the
     * input as it was typed.
     *
     * @return array{id:int,username:string,email:?string}
     */
    public function finish(string $code, string $username, string $password): array
    {
        Users::checkLength($password);
        $now = ($this->clock)();
        if (!$this->proofValid($code, $now)) {
            throw new RecoveryDenied();
        }
        [$where, $value] = Users::loginMatch($username);
        $st = $this->db->pdo()->prepare('select id, username, email from users where ' . $where);
        $st->execute([$value]);
        $row = $st->fetch();
        if ($row === false) {
            throw AuthError::of(AuthError::UNKNOWN_USER);
        }
        $id = (int) $row['id'];
        $hash = Password::hash($password);
        // Check again in the write transaction: two concurrent finishes with the same code succeed
        // only once. Writing happens only after all checks; the error comes after the transaction (which
        // then has written nothing; Database::tx would roll back on an exception as well).
        $result = $this->db->tx(static function (PDO $pdo) use ($code, $id, $hash, $now): string {
            if (!self::codeExists($pdo, $code, $now)) {
                return 'denied';
            }
            // Exactly one admin: first demote the previous one, then promote this account (index users_one_admin).
            $pdo->prepare("update users set role = 'member' where role = 'admin' and id <> ?")->execute([$id]);
            $st = $pdo->prepare("update users set pw_hash = ?, role = 'admin', disabled_at = null, failed_logins = 0, locked_until = null where id = ?");
            $st->execute([$hash, $id]);
            if ($st->rowCount() === 0) {
                // Throw instead of returning: Database::tx then also rolls back the demotion above.
                throw AuthError::of(AuthError::UNKNOWN_USER);
            }
            $pdo->prepare('delete from web_sessions where user_id = ?')->execute([$id]);
            $pdo->exec('delete from recovery_codes');
            return 'ok';
        });
        if ($result === 'denied') {
            throw new RecoveryDenied();
        }
        // If the deletion fails, the file is worthless anyway: its code is no longer in the database.
        $this->removeFile();
        return ['id' => $id, 'username' => (string) $row['username'], 'email' => $row['email'] === null ? null : (string) $row['email']];
    }

    private static function hash(string $code): string
    {
        return hash('sha256', $code, true);
    }

    private function path(): string
    {
        return $this->paths->dataDir() . '/' . self::FILE;
    }

    /** Form of the code, file with exactly this code and valid code in the database (shared by check and finish). */
    private function proofValid(string $code, int $now): bool
    {
        return preg_match(self::CODE_PATTERN, $code) === 1 && $this->fileMatches($code, $now) && self::codeExists($this->db->pdo(), $code, $now);
    }

    /** Is the code there (only its hash is in the table) and is it still valid at the point in time $now? */
    private static function codeExists(PDO $pdo, string $code, int $now): bool
    {
        $st = $pdo->prepare('select 1 from recovery_codes where code_hash = ? and expires_at > ?');
        $st->bindValue(1, self::hash($code), PDO::PARAM_LOB);
        $st->bindValue(2, $now, PDO::PARAM_INT);
        $st->execute();
        $found = $st->fetchColumn() !== false;
        $st->closeCursor();
        return $found;
    }

    /** The file contains exactly the code and is younger than TTL (see ProofFile); a file that is too old is deleted. */
    private function fileMatches(string $code, int $now): bool
    {
        if (ProofFile::matches($this->path(), $code, $now, self::TTL)) {
            return true;
        }
        $this->removeIfStale($now);
        return false;
    }

    /** Deletes a file left behind that is older than TTL. */
    private function removeIfStale(int $now): void
    {
        if (ProofFile::stale($this->path(), $now, self::TTL)) {
            $this->removeFile();
        }
    }

    /** Deletes the file if it is a regular file; a symlink or its target stay untouched. */
    private function removeFile(): void
    {
        ProofFile::remove($this->path());
    }
}
