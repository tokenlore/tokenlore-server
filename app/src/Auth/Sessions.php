<?php

declare(strict_types=1);

namespace Tokenlore\Auth;

use Closure;
use PDO;
use PDOException;
use Tokenlore\Db\Database;
use Tokenlore\Http\SessionResolver;

// Web sessions like internal/auth/sessions.go: sign-in with block after failed attempts, password change, change of
// one's own username,
// sign-out and revocation, plus the list of one's own sign-ins. The database only holds sha256(token) as a BLOB;
// outward a session carries the random public_id. Blocked accounts (disabled_at)
// do not sign in, their sessions are not valid. Times are Unix seconds.
final class Sessions implements SessionResolver
{
    /** Absolute validity of a web session: 14 days. */
    public const TTL = 14 * 24 * 3600;
    /** This many failed attempts block the account for LOCK_DURATION. */
    public const MAX_FAILED_LOGINS = 10;
    public const LOCK_DURATION = 15 * 60;
    /** "Last active" is written at most this often (seconds), not on every request. */
    public const SEEN_INTERVAL = 5 * 60;
    /** Results of revokeOne. */
    public const REVOKED = 'revoked';
    public const CURRENT = 'current';
    public const UNKNOWN = 'unknown';

    private readonly ?Closure $afterLockCheck;

    /**
     * @param (callable(): void)|null $afterLockCheck test hook between the block check and completion
     */
    public function __construct(private readonly Database $db, ?callable $afterLockCheck = null)
    {
        $this->afterLockCheck = $afterLockCheck === null ? null : Closure::fromCallable($afterLockCheck);
    }

    /** sha256(token) as raw bytes; only this value is stored in web_sessions.token_hash. */
    public static function hashToken(string $token): string
    {
        return hash('sha256', $token, true);
    }

    /**
     * Checks the credentials and creates a session. $user: username or e-mail address of the account
     * (Users::loginMatch).
     * Errors: BAD_CREDENTIALS (unknown, wrong or account blocked) or LOCKED (too many failed attempts). LOCKED also
     * costs a password check; outward the sign-in answers to it just like to BAD_CREDENTIALS (AuthHandlers).
     * $userAgent: User-Agent header; only browser and system are stored (UserAgent::describe).
     *
     * @return array{uid:int,token:string,csrf:string}
     */
    public function login(string $user, string $pw, int $now, ?string $userAgent = null): array
    {
        [$where, $value] = Users::loginMatch($user);
        $st = $this->db->pdo()->prepare('select id, pw_hash, locked_until, disabled_at from users where ' . $where);
        $st->execute([$value]);
        $row = $st->fetch();
        if ($row === false) {
            // Effort like for a real account, against timing side channels.
            Password::verify(self::dummyHash(), $pw);
            throw AuthError::of(AuthError::BAD_CREDENTIALS);
        }
        $id = (int) $row['id'];
        $hash = (string) $row['pw_hash'];
        if ($row['disabled_at'] !== null) {
            // Blocked account: answer and effort like for a wrong password, nothing is counted.
            Password::verify($hash, $pw);
            throw AuthError::of(AuthError::BAD_CREDENTIALS, $id);
        }
        // Blocked after failed attempts: do not count, but compute the hash like for a check, so that the duration does not
        // reveal that the account exists (the answer matches the one for a wrong password). The result does not count.
        if ($row['locked_until'] !== null && (int) $row['locked_until'] > $now) {
            Password::verify($hash, $pw);
            throw AuthError::of(AuthError::LOCKED, $id);
        }
        $this->afterLockCheck();
        if (!Password::verify($hash, $pw)) {
            throw $this->countFailure($id, $now);
        }
        // A reason (string) instead of the session: rejected, nothing written (see resetFailures).
        $result = $this->db->tx(static function (PDO $pdo) use ($id, $hash, $now, $userAgent): array|string {
            return self::resetFailures($pdo, $id, $hash, $now) ?? self::open($pdo, $id, $now, $userAgent);
        });
        if (is_string($result)) {
            throw AuthError::of($result, $id);
        }
        return ['uid' => $id] + $result;
    }

    /**
     * Creates a session for $uid inside a running transaction, without a password check (sign-in, redeemed link)
     * and cleans up expired sessions of all accounts while doing so. $userAgent: User-Agent header; only
     * browser and system are stored (UserAgent::describe).
     *
     * @return array{token:string,csrf:string}
     */
    public static function open(PDO $pdo, int $uid, int $now, ?string $userAgent): array
    {
        $token = self::randomToken();
        $csrf = self::randomToken();
        $ua = UserAgent::describe($userAgent);
        // Clean up expired sessions of all accounts together (otherwise they would only disappear at the next call).
        $del = $pdo->prepare('delete from web_sessions where expires_at <= ?');
        $del->bindValue(1, $now, PDO::PARAM_INT);
        $del->execute();
        $st = $pdo->prepare('insert into web_sessions (token_hash, user_id, csrf_token, created_at, expires_at,
            public_id, ua_browser, ua_system, last_seen_at) values (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $st->bindValue(1, self::hashToken($token), PDO::PARAM_LOB);
        $st->bindValue(2, $uid, PDO::PARAM_INT);
        $st->bindValue(3, $csrf);
        $st->bindValue(4, $now, PDO::PARAM_INT);
        $st->bindValue(5, $now + self::TTL, PDO::PARAM_INT);
        $st->bindValue(6, bin2hex(random_bytes(16)));
        $st->bindValue(7, $ua['browser']);
        $st->bindValue(8, $ua['system']);
        $st->bindValue(9, $now, PDO::PARAM_INT);
        $st->execute();
        return ['token' => $token, 'csrf' => $csrf];
    }

    /**
     * User, CSRF token, role and "Team overview" switch (Team\TeamView) for a session token, freshly read from users on
     * every request; expired sessions are deleted. Records "last active" when the last
     * entry is at least SEEN_INTERVAL old.
     *
     * @return array{uid:int,csrf:string,role:string,team_view:bool}|null
     */
    public function user(string $token, int $now): ?array
    {
        $st = $this->db->pdo()->prepare('select s.user_id, s.csrf_token, s.expires_at, s.last_seen_at, u.role, u.disabled_at, u.team_view
            from web_sessions s join users u on u.id = s.user_id where s.token_hash = ?');
        $st->bindValue(1, self::hashToken($token), PDO::PARAM_LOB);
        $st->execute();
        $row = $st->fetch();
        $st->closeCursor();
        if ($row === false || $row['disabled_at'] !== null) {
            return null;
        }
        if ((int) $row['expires_at'] <= $now) {
            $this->logout($token);
            return null;
        }
        if ($row['last_seen_at'] === null || $now - (int) $row['last_seen_at'] >= self::SEEN_INTERVAL) {
            // Only a timestamp: if the database is currently locked (SQLITE_BUSY), it stays old and the request goes on
            // without waiting for the lock.
            $pdo = $this->db->pdo();
            $wait = (int) $pdo->query('PRAGMA busy_timeout')->fetchColumn();
            $pdo->exec('PRAGMA busy_timeout = 0');
            try {
                $up = $pdo->prepare('update web_sessions set last_seen_at = ? where token_hash = ?');
                $up->bindValue(1, $now, PDO::PARAM_INT);
                $up->bindValue(2, self::hashToken($token), PDO::PARAM_LOB);
                $up->execute();
            } catch (PDOException) {
            } finally {
                $pdo->exec('PRAGMA busy_timeout = ' . $wait);
            }
        }
        return ['uid' => (int) $row['user_id'], 'csrf' => (string) $row['csrf_token'], 'role' => (string) $row['role'],
            'team_view' => (int) $row['team_view'] === 1];
    }

    /** Deletes the session; an unknown token is not an error. */
    public function logout(string $token): void
    {
        $st = $this->db->pdo()->prepare('delete from web_sessions where token_hash = ?');
        $st->bindValue(1, self::hashToken($token), PDO::PARAM_LOB);
        $st->execute();
    }

    /**
     * The running web sign-ins of the user, the current one ($currentTokenHash, raw bytes) first, then the most recently
     * active ones. Without token hash and CSRF token; times in Unix seconds.
     *
     * @return list<array{id:string,browser:string,system:string,created_at:int,last_seen_at:int,current:bool}>
     */
    public function list(int $uid, string $currentTokenHash, int $now): array
    {
        $st = $this->db->pdo()->prepare('select token_hash, public_id, ua_browser, ua_system, created_at,
            coalesce(last_seen_at, created_at) as last_seen_at from web_sessions
            where user_id = ? and expires_at > ? and public_id is not null');
        $st->bindValue(1, $uid, PDO::PARAM_INT);
        $st->bindValue(2, $now, PDO::PARAM_INT);
        $st->execute();
        $out = [];
        foreach ($st->fetchAll() as $row) {
            $out[] = [
                'id' => (string) $row['public_id'],
                'browser' => (string) $row['ua_browser'],
                'system' => (string) $row['ua_system'],
                'created_at' => (int) $row['created_at'],
                'last_seen_at' => (int) $row['last_seen_at'],
                'current' => hash_equals((string) $row['token_hash'], $currentTokenHash),
            ];
        }
        usort($out, static fn(array $a, array $b): int => [$b['current'], $b['last_seen_at'], $b['created_at'], $a['id']]
            <=> [$a['current'], $a['last_seen_at'], $a['created_at'], $b['id']]);
        return $out;
    }

    /**
     * Signs out a single running session of the user. REVOKED: ended; CURRENT: this is the current one
     * ($currentTokenHash), it stays (sign-out goes through logout); UNKNOWN: no running session of this user.
     */
    public function revokeOne(int $uid, string $publicId, string $currentTokenHash, int $now): string
    {
        $st = $this->db->pdo()->prepare('select token_hash from web_sessions where user_id = ? and public_id = ? and expires_at > ?');
        $st->bindValue(1, $uid, PDO::PARAM_INT);
        $st->bindValue(2, $publicId);
        $st->bindValue(3, $now, PDO::PARAM_INT);
        $st->execute();
        $hash = $st->fetchColumn();
        if ($hash === false) {
            return self::UNKNOWN;
        }
        if (hash_equals((string) $hash, $currentTokenHash)) {
            return self::CURRENT;
        }
        $del = $this->db->pdo()->prepare('delete from web_sessions where user_id = ? and public_id = ?');
        $del->bindValue(1, $uid, PDO::PARAM_INT);
        $del->bindValue(2, $publicId);
        $del->execute();
        return $del->rowCount() > 0 ? self::REVOKED : self::UNKNOWN;
    }

    /** Ends all sessions of the user except $keepTokenHash (raw bytes; null: all) and returns their count. */
    public function revoke(int $uid, ?string $keepTokenHash): int
    {
        return self::revokeWith($this->db->pdo(), $uid, $keepTokenHash);
    }

    /**
     * Checks the current password by the same rules as the sign-in (a failed attempt counts, during a
     * block nothing is checked), sets the new one and ends all sessions except $keepTokenHash.
     * Errors: PASSWORD_TOO_SHORT, UNKNOWN_USER, LOCKED, BAD_CREDENTIALS.
     */
    public function changePassword(int $uid, string $current, string $next, ?string $keepTokenHash, int $now): void
    {
        Users::checkLength($next);
        $hash = $this->checkCurrent($uid, $current, $now);
        $newHash = Password::hash($next);
        $refused = $this->db->tx(static function (PDO $pdo) use ($uid, $hash, $newHash, $now, $keepTokenHash): ?string {
            $refused = self::resetFailures($pdo, $uid, $hash, $now);
            if ($refused !== null) {
                return $refused;
            }
            $pdo->prepare('update users set pw_hash = ? where id = ?')->execute([$newHash, $uid]);
            self::revokeWith($pdo, $uid, $keepTokenHash);
            return null;
        });
        if ($refused !== null) {
            throw AuthError::of($refused);
        }
    }

    /**
     * Changes one's own username after checking the current password (rules like changePassword). Sessions,
     * devices and figures are tied to the ID and stay; afterwards only the new name can sign in.
     * Errors: INVALID_USERNAME (before the password check, does not count), UNKNOWN_USER, LOCKED, BAD_CREDENTIALS,
     * USERNAME_TAKEN (only after the correct password, so that nobody learns of taken names without a password).
     */
    public function changeUsername(int $uid, string $current, string $username, int $now): void
    {
        Users::checkName($username);
        $hash = $this->checkCurrent($uid, $current, $now);
        $refused = $this->db->tx(static function (PDO $pdo) use ($uid, $hash, $username, $now): ?string {
            $refused = self::resetFailures($pdo, $uid, $hash, $now);
            if ($refused !== null) {
                return $refused;
            }
            // USERNAME_TAKEN is thrown, Database::tx then also rolls back the resetting of the failed attempts.
            Users::rename($pdo, $uid, $username);
            return null;
        });
        if ($refused !== null) {
            throw AuthError::of($refused);
        }
    }

    /**
     * Confirms a change with the current password (rules like changePassword: a failed attempt counts, during a
     * block nothing is checked; on success the error counter is reset). Otherwise changes nothing; for changes
     * outside this class, such as one's own e-mail address. Errors: UNKNOWN_USER, LOCKED, BAD_CREDENTIALS.
     */
    public function confirmPassword(int $uid, string $current, int $now): void
    {
        $hash = $this->checkCurrent($uid, $current, $now);
        $refused = $this->db->tx(static fn(PDO $pdo): ?string => self::resetFailures($pdo, $uid, $hash, $now));
        if ($refused !== null) {
            throw AuthError::of($refused, $uid);
        }
    }

    /**
     * Checks the current password of $uid like the sign-in (not during a block, a failed attempt counts) and
     * returns the checked hash; the caller confirms it in its write transaction with resetFailures.
     * Errors: UNKNOWN_USER, LOCKED, BAD_CREDENTIALS.
     */
    private function checkCurrent(int $uid, string $current, int $now): string
    {
        $st = $this->db->pdo()->prepare('select pw_hash, locked_until from users where id = ?');
        $st->execute([$uid]);
        $row = $st->fetch();
        if ($row === false) {
            throw AuthError::of(AuthError::UNKNOWN_USER);
        }
        if ($row['locked_until'] !== null && (int) $row['locked_until'] > $now) {
            throw AuthError::of(AuthError::LOCKED);
        }
        $this->afterLockCheck();
        $hash = (string) $row['pw_hash'];
        if (!Password::verify($hash, $current)) {
            throw $this->countFailure($uid, $now);
        }
        return $hash;
    }

    public static function randomToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    /**
     * Counts a failed attempt in one statement; at the tenth the account is blocked. If the block has already expired,
     * the counting starts anew; an active block stays untouched. Returns the matching error.
     */
    private function countFailure(int $id, int $now): AuthError
    {
        $st = $this->db->pdo()->prepare('update users set
            failed_logins = case when locked_until is not null then 1 else failed_logins + 1 end,
            locked_until = case when (case when locked_until is not null then 1 else failed_logins + 1 end) >= :max
                then :until else null end
            where id = :id and (locked_until is null or locked_until <= :now)');
        // Bind as numbers: execute([...]) binds text, and in SQLite every number is smaller than text.
        foreach (['max' => self::MAX_FAILED_LOGINS, 'until' => $now + self::LOCK_DURATION, 'id' => $id, 'now' => $now] as $k => $v) {
            $st->bindValue($k, $v, PDO::PARAM_INT);
        }
        $st->execute();
        // No row: the block is active by now, answer as for a correct password.
        return AuthError::of($st->rowCount() === 0 ? AuthError::LOCKED : AuthError::BAD_CREDENTIALS, $id);
    }

    /**
     * Inside the write transaction: if a block is active by now, LOCKED. If the account is blocked or the
     * hash has changed since the check (a reset or password change in between), BAD_CREDENTIALS as for a wrong
     * password, so that nothing succeeds with the old password. Otherwise the error counter is reset (null).
     * Returns the reason instead of throwing: the caller throws it only after the transaction, which ends normally
     * (nothing is written before the reason). Database::tx would roll back cleanly on an exception as well.
     */
    private static function resetFailures(PDO $pdo, int $id, string $checkedHash, int $now): ?string
    {
        $st = $pdo->prepare('select pw_hash, locked_until, disabled_at from users where id = ?');
        $st->execute([$id]);
        $row = $st->fetch();
        if ($row === false) {
            return AuthError::BAD_CREDENTIALS;
        }
        if ($row['locked_until'] !== null && (int) $row['locked_until'] > $now) {
            return AuthError::LOCKED;
        }
        if ($row['disabled_at'] !== null || !hash_equals((string) $row['pw_hash'], $checkedHash)) {
            return AuthError::BAD_CREDENTIALS;
        }
        $pdo->prepare('update users set failed_logins = 0, locked_until = null where id = ?')->execute([$id]);
        return null;
    }

    private static function revokeWith(PDO $pdo, int $uid, ?string $keepTokenHash): int
    {
        if ($keepTokenHash === null) {
            $st = $pdo->prepare('delete from web_sessions where user_id = ?');
            $st->bindValue(1, $uid, PDO::PARAM_INT);
        } else {
            $st = $pdo->prepare('delete from web_sessions where user_id = ? and token_hash <> ?');
            $st->bindValue(1, $uid, PDO::PARAM_INT);
            $st->bindValue(2, $keepTokenHash, PDO::PARAM_LOB);
        }
        $st->execute();
        return $st->rowCount();
    }

    private function afterLockCheck(): void
    {
        if ($this->afterLockCheck !== null) {
            ($this->afterLockCheck)();
        }
    }

    /**
     * Fixed hash for unknown users with the same parameters as Password::hash, hard-coded,
     * because every PHP request starts fresh and a freshly computed hash would double the effort. In the tests
     * (Password::useTestCostInTests) it is computed once per process with the small test parameters.
     */
    private static function dummyHash(): string
    {
        if (Password::testCostActive()) {
            static $testHash = null;
            return $testHash ??= Password::hash('dummy-' . bin2hex(random_bytes(8)));
        }
        return PASSWORD_ARGON2_PROVIDER === 'standard'
            ? '$argon2id$v=19$m=65536,t=3,p=2$ZUJvcWp3MHBlMi53TjRhWQ$wjziZWCjalNhIvW+2R1Ix1LynwIm3JwJUHikZGhMJF0'
            : '$argon2id$v=19$m=65536,t=3,p=1$Wjg3bGlwSjNZd1pvWGJHZg$3aBup+n63UO1M0o/aSlljN4FQBGuugkfGmNIyYnmOKo';
    }
}
