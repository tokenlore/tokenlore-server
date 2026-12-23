<?php

declare(strict_types=1);

namespace Tokenlore\Team;

use Closure;
use PDO;
use Tokenlore\Auth\Password;
use Tokenlore\Auth\Sessions;
use Tokenlore\Auth\Users;
use Tokenlore\Db\Database;
use Tokenlore\Email\AddressError;
use Tokenlore\Email\Addresses;
use Tokenlore\Mail\MailText;
use Tokenlore\Util\Sql;

// Invitations (table account_links, migration 0010). The admin enters address and language; Team\Invitations sends
// the link by email to that address. Whoever opens it sees the address, picks a username and password and
// is then logged in; the new account has the address confirmed.
//
// Only the check value of the token is stored; the token itself appears only in the mail (return value of invite and renew).
// An invitation becomes invalid by redeeming (entry deleted right away), expiry, withdrawing, "Erneut senden" (the same
// row with a new token) or by the address being attached to an account in the meantime (TAKEN; determined when
// checking, redeeming, sending again and in the list). Ones that became invalid stay KEEP_ENDED seconds in the admin's
// list, after that purge() deletes them on the next call of list, create, check or redeem, without cron; "Entfernen"
// (remove) deletes them right away.
//
// Per address (ignoring case) there is at most one invitation: invite rejects an open one (LinkError INVITE_OPEN with
// its ID, the page points to "Erneut senden"), and replaces one that became invalid.
final class Links
{
    public const INVITE_TTL = 7 * 86400;
    /** How long (seconds) an invitation that became invalid still stays in the list. */
    public const KEEP_ENDED = 7 * 86400;

    public const OPEN = 'open';
    public const EXPIRED = 'expired';
    public const REVOKED = 'revoked';
    /** The address is now attached to an account. */
    public const TAKEN = 'taken';

    private const TOKEN_PATTERN = '/^[A-Za-z0-9_-]{43}\z/';

    private readonly Closure $clock;

    /** @param (callable(): int)|null $clock Unix seconds (default: time()) */
    public function __construct(private readonly Database $db, ?callable $clock = null)
    {
        $this->clock = $clock === null ? time(...) : Closure::fromCallable($clock);
    }

    /**
     * New invitation for $email (trimmed) in the language $lang. An invitation that became invalid for the same
     * address is replaced. Errors: AddressError INVALID, TAKEN (address attached to an account); LinkError INVITE_OPEN
     * (open invitation for this address, with its ID).
     *
     * @return array{id:int,email:string,lang:string,token:string,expires_at:int}
     */
    public function invite(int $by, string $email, string $lang): array
    {
        $email = Addresses::clean($email);
        self::checkLang($lang);
        $now = ($this->clock)();
        $token = Sessions::randomToken();
        $id = $this->db->tx(static function (PDO $pdo) use ($by, $email, $lang, $now, $token): int {
            self::purgeWith($pdo, $now);
            if (self::accountHas($pdo, $email)) {
                throw new AddressError(AddressError::TAKEN);
            }
            $st = $pdo->prepare('select id, expires_at, ended_at from account_links where email = ? collate nocase');
            $st->execute([$email]);
            $old = $st->fetch();
            $st->closeCursor();
            if ($old !== false) {
                if ($old['ended_at'] === null && (int) $old['expires_at'] > $now) {
                    throw new LinkError(LinkError::INVITE_OPEN, (int) $old['id']);
                }
                Sql::run($pdo, 'delete from account_links where id = ?', [(int) $old['id']]);
            }
            $st = $pdo->prepare('insert into account_links (token_hash, email, lang, created_by, created_at, expires_at) values (?, ?, ?, ?, ?, ?)');
            $st->bindValue(1, self::tokenHash($token), PDO::PARAM_LOB);
            $st->bindValue(2, $email);
            $st->bindValue(3, $lang);
            $st->bindValue(4, $by, PDO::PARAM_INT);
            $st->bindValue(5, $now, PDO::PARAM_INT);
            $st->bindValue(6, $now + self::INVITE_TTL, PDO::PARAM_INT);
            $st->execute();
            return (int) $pdo->lastInsertId();
        });
        return ['id' => $id, 'email' => $email, 'lang' => $lang, 'token' => $token, 'expires_at' => $now + self::INVITE_TTL];
    }

    /**
     * "Erneut senden" for the invitation $id, even if it is already invalid: new token, full period; the old link
     * is no longer valid. Address and language stay. Errors: LinkError UNKNOWN; AddressError TAKEN if the address
     * is now attached to an account (the invitation then counts as invalid, TAKEN).
     *
     * @return array{id:int,email:string,lang:string,token:string,expires_at:int}
     */
    public function renew(int $by, int $id): array
    {
        $now = ($this->clock)();
        $token = Sessions::randomToken();
        $result = $this->db->tx(static function (PDO $pdo) use ($by, $id, $now, $token): array|string {
            $st = $pdo->prepare('select email, lang from account_links where id = ?');
            $st->bindValue(1, $id, PDO::PARAM_INT);
            $st->execute();
            $link = $st->fetch();
            $st->closeCursor();
            if ($link === false) {
                return LinkError::UNKNOWN;
            }
            if (self::accountHas($pdo, (string) $link['email'])) {
                self::endTaken($pdo, $id, $now);
                return AddressError::TAKEN;
            }
            $st = $pdo->prepare('update account_links set token_hash = ?, created_by = ?, created_at = ?, expires_at = ?, ended_at = null,
                ended_reason = null where id = ?');
            $st->bindValue(1, self::tokenHash($token), PDO::PARAM_LOB);
            $st->bindValue(2, $by, PDO::PARAM_INT);
            $st->bindValue(3, $now, PDO::PARAM_INT);
            $st->bindValue(4, $now + self::INVITE_TTL, PDO::PARAM_INT);
            $st->bindValue(5, $id, PDO::PARAM_INT);
            $st->execute();
            return ['email' => (string) $link['email'], 'lang' => (string) $link['lang']];
        });
        // Thrown only after the transaction: Database::tx would otherwise roll back the marking as TAKEN.
        if ($result === LinkError::UNKNOWN) {
            throw new LinkError(LinkError::UNKNOWN);
        }
        if ($result === AddressError::TAKEN) {
            throw new AddressError(AddressError::TAKEN);
        }
        return ['id' => $id, 'email' => $result['email'], 'lang' => $result['lang'], 'token' => $token, 'expires_at' => $now + self::INVITE_TTL];
    }

    /**
     * Deletes the invitation $id as long as it still carries the token $token: the email with this token did not go
     * out (Team\Invitations::invite). An invitation renewed in the meantime stays.
     */
    public function discard(int $id, string $token): void
    {
        $this->db->tx(static function (PDO $pdo) use ($id, $token): void {
            $st = $pdo->prepare('delete from account_links where id = ? and token_hash = ?');
            $st->bindValue(1, $id, PDO::PARAM_INT);
            $st->bindValue(2, self::tokenHash($token), PDO::PARAM_LOB);
            $st->execute();
        });
    }

    /** "Zurückziehen": the open invitation $id is no longer valid. Errors: LinkError UNKNOWN, NOT_OPEN (already invalid). */
    public function revoke(int $id): void
    {
        $now = ($this->clock)();
        $this->db->tx(static function (PDO $pdo) use ($id, $now): void {
            $st = $pdo->prepare("update account_links set ended_at = :now, ended_reason = 'revoked'
                where id = :id and ended_at is null and expires_at > :now");
            $st->bindValue(':now', $now, PDO::PARAM_INT);
            $st->bindValue(':id', $id, PDO::PARAM_INT);
            $st->execute();
            if ($st->rowCount() > 0) {
                return;
            }
            $exists = $pdo->prepare('select 1 from account_links where id = ?');
            $exists->execute([$id]);
            throw new LinkError($exists->fetchColumn() === false ? LinkError::UNKNOWN : LinkError::NOT_OPEN);
        });
    }

    /**
     * "Entfernen": deletes the invitation $id that became invalid right away. false if it no longer exists (removed in
     * another tab, cleaned up or replaced): the goal is reached then, not an error. Errors: LinkError
     * STILL_OPEN if it is valid, for example because it has been sent again in the meantime.
     */
    public function remove(int $id): bool
    {
        $now = ($this->clock)();
        return $this->db->tx(static function (PDO $pdo) use ($id, $now): bool {
            $st = $pdo->prepare('delete from account_links where id = :id and (ended_at is not null or expires_at <= :now)');
            $st->bindValue(':id', $id, PDO::PARAM_INT);
            $st->bindValue(':now', $now, PDO::PARAM_INT);
            $st->execute();
            if ($st->rowCount() > 0) {
                return true;
            }
            $exists = $pdo->prepare('select 1 from account_links where id = ?');
            $exists->execute([$id]);
            if ($exists->fetchColumn() !== false) {
                throw new LinkError(LinkError::STILL_OPEN);
            }
            return false;
        });
    }

    /**
     * All invitations for the members page (cleans up first and marks open ones whose address is now attached to an
     * account as TAKEN), by creation date. status: open, expired, revoked or taken; ended_at: invalid since when
     * (for expired the expiry), null if open. Times as RFC 3339 in UTC.
     *
     * @return list<array{id:int,email:string,lang:string,status:string,created_at:string,expires_at:string,ended_at:?string}>
     */
    public function list(): array
    {
        $now = ($this->clock)();
        $rows = $this->db->tx(static function (PDO $pdo) use ($now): array {
            self::purgeWith($pdo, $now);
            $st = $pdo->prepare("update account_links set ended_at = ?, ended_reason = 'taken'
                where ended_at is null and exists (select 1 from users u where u.email = account_links.email collate nocase)");
            $st->bindValue(1, $now, PDO::PARAM_INT);
            $st->execute();
            return $pdo->query('select id, email, lang, created_at, expires_at, ended_at, ended_reason from account_links
                order by created_at, id')->fetchAll();
        });
        $out = [];
        foreach ($rows as $row) {
            $ended = $row['ended_at'] !== null ? (int) $row['ended_at'] : null;
            $expires = (int) $row['expires_at'];
            $status = match (true) {
                $ended !== null => (string) $row['ended_reason'],
                $expires <= $now => self::EXPIRED,
                default => self::OPEN,
            };
            $endedAt = $ended ?? ($status === self::EXPIRED ? $expires : null);
            $out[] = [
                'id' => (int) $row['id'],
                'email' => (string) $row['email'],
                'lang' => (string) $row['lang'],
                'status' => $status,
                'created_at' => Members::iso((int) $row['created_at']),
                'expires_at' => Members::iso($expires),
                'ended_at' => $endedAt === null ? null : Members::iso($endedAt),
            ];
        }
        return $out;
    }

    /**
     * What the page of the link shows: the invited address. Cleans up first. Errors: LinkError GONE, the same for
     * every invalid or unknown link; EMAIL_TAKEN if the address is now attached to an account (the invitation
     * is invalid afterwards).
     *
     * @return array{email:string}
     */
    public function check(string $token): array
    {
        $now = ($this->clock)();
        $result = $this->db->tx(static function (PDO $pdo) use ($token, $now): array|string {
            self::purgeWith($pdo, $now);
            $link = self::findOpen($pdo, $token, $now);
            if ($link === null) {
                return LinkError::GONE;
            }
            if (self::accountHas($pdo, $link['email'])) {
                self::endTaken($pdo, $link['id'], $now);
                return LinkError::EMAIL_TAKEN;
            }
            return ['email' => $link['email']];
        });
        if (is_string($result)) {
            throw new LinkError($result);
        }
        return $result;
    }

    /**
     * Redeems the invitation: creates the account $username as a member with the invited address (confirmed), deletes
     * the invitation and creates a session (like Sessions::login), all in one transaction.
     *
     * Order: link valid (otherwise GONE), then the form of name and password (AuthError INVALID_USERNAME,
     * PASSWORD_TOO_SHORT), then the address (now attached to an account: EMAIL_TAKEN, the invitation is invalid
     * afterwards), only then the expensive password hash and lastly the name (AuthError USERNAME_TAKEN; the
     * invitation stays valid).
     *
     * @param string|null $userAgent User-Agent header for the new session
     * @return array{uid:int,token:string,csrf:string}
     */
    public function redeem(string $token, string $username, string $password, ?string $userAgent = null): array
    {
        $this->check($token);
        Users::checkName($username);
        Users::checkLength($password);
        $hash = Password::hash($password);
        $now = ($this->clock)();
        $result = $this->db->tx(static function (PDO $pdo) use ($token, $now, $username, $hash, $userAgent): array|string {
            // Checked again in the write transaction: two simultaneous redemptions succeed only once, and a link
            // renewed, withdrawn or expired in the meantime is no longer valid.
            $link = self::findOpen($pdo, $token, $now);
            if ($link === null) {
                return LinkError::GONE;
            }
            if (self::accountHas($pdo, $link['email'])) {
                self::endTaken($pdo, $link['id'], $now);
                return LinkError::EMAIL_TAKEN;
            }
            $uid = Users::insert($pdo, $username, $hash);
            Sql::run($pdo, 'update users set email = ?, email_confirmed = 1 where id = ?', [$link['email'], $uid]);
            Sql::run($pdo, 'delete from account_links where id = ?', [$link['id']]);
            return ['uid' => $uid] + Sessions::open($pdo, $uid, $now, $userAgent);
        });
        if (is_string($result)) {
            throw new LinkError($result);
        }
        return $result;
    }

    /** Deletes invitations that have been invalid for at least KEEP_ENDED seconds. */
    public function purge(): void
    {
        $now = ($this->clock)();
        $this->db->tx(static fn(PDO $pdo) => self::purgeWith($pdo, $now));
    }

    private static function purgeWith(PDO $pdo, int $now): void
    {
        $st = $pdo->prepare('delete from account_links where coalesce(ended_at, expires_at) <= ?');
        $st->bindValue(1, $now - self::KEEP_ENDED, PDO::PARAM_INT);
        $st->execute();
    }

    /** @return array{id:int,email:string}|null the open invitation for $token; null if it is not valid */
    private static function findOpen(PDO $pdo, string $token, int $now): ?array
    {
        if (preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            return null;
        }
        $st = $pdo->prepare('select id, email from account_links where token_hash = ? and ended_at is null and expires_at > ?');
        $st->bindValue(1, self::tokenHash($token), PDO::PARAM_LOB);
        $st->bindValue(2, $now, PDO::PARAM_INT);
        $st->execute();
        $row = $st->fetch();
        $st->closeCursor();
        return $row === false ? null : ['id' => (int) $row['id'], 'email' => (string) $row['email']];
    }

    /** Is $email (ignoring case) attached to an account, confirmed or set by the admin? */
    private static function accountHas(PDO $pdo, string $email): bool
    {
        $st = $pdo->prepare('select 1 from users where email = ? collate nocase');
        $st->execute([$email]);
        return $st->fetchColumn() !== false;
    }

    private static function endTaken(PDO $pdo, int $id, int $now): void
    {
        Sql::run($pdo, "update account_links set ended_at = ?, ended_reason = 'taken' where id = ?", [$now, $id]);
    }

    private static function checkLang(string $lang): void
    {
        if (!in_array($lang, MailText::LANGS, true)) {
            throw new \InvalidArgumentException('Unknown language: ' . $lang);
        }
    }

    private static function tokenHash(string $token): string
    {
        return hash('sha256', $token, true);
    }
}
