<?php

declare(strict_types=1);

namespace Tokenlore\Email;

use Closure;
use PDO;
use Tokenlore\Auth\AuthError;
use Tokenlore\Db\Database;
use Tokenlore\Mail\MailConfigError;
use Tokenlore\Mail\MailError;
use Tokenlore\Mail\Mailer;
use Tokenlore\Mail\MailText;
use Tokenlore\Mail\Message;
use Tokenlore\Util\Sql;

// E-mail addresses of the accounts (columns email, email_confirmed, email_pending in users, migration 0009).
//
// The user's own address: requestCode notes the new address as pending and sends a code there after the response
// (Codes, purpose confirm; limits CodeQuota); until confirm the old one still applies. After confirming, the
// old address gets the notice "Adresse geändert" if it was a different one. Whether the current password is needed (when the address is already
// confirmed), the handler checks.
// If the new address is already attached to another account, requestCode answers as usual, but sends no code and
// no mail (I5): this way one cannot try out which addresses are taken; and it can never be confirmed.
//
// The admin sets the address of a member directly (setByAdmin): it applies immediately, but is unconfirmed; the member
// confirms it after sign-in like any other. Every change of the address deletes the open codes of the account,
// so that no code sent to an address that is no longer valid can still unlock anything.
//
// Mails go in the language of the page that triggers them ($lang), with the public address of the server ($server).
final class Addresses
{
    private readonly Closure $clock;

    /** @param (callable(): int)|null $clock Unix seconds (default: time()) */
    public function __construct(private readonly Database $db, private readonly Mailer $mailer, ?callable $clock = null)
    {
        $this->clock = $clock === null ? time(...) : Closure::fromCallable($clock);
    }

    /** @return array{address:?string, confirmed:bool, pending:?string} address of the account (all empty for an unknown account) */
    public function of(int $uid): array
    {
        $row = self::row($this->db->pdo(), $uid);
        return [
            'address' => $row['email'] ?? null,
            'confirmed' => ($row['email_confirmed'] ?? 0) === 1,
            'pending' => $row['email_pending'] ?? null,
        ];
    }

    /** The confirmed address of the account or null (test mail, duty page). */
    public function confirmed(int $uid): ?string
    {
        $a = $this->of($uid);
        return $a['confirmed'] ? $a['address'] : null;
    }

    /**
     * Notes the user's own new address $address as pending and issues a code for it; an earlier code to
     * confirm is no longer valid afterwards. The code is only sent after the response (R4): the return value send is the
     * work for it (Http\Response::withAfter). It returns null or, if sending failed, the kind of error; then
     * the code is discarded and the slot in the limits returned, the address stays pending (as with a taken one,
     * so that /api/me reveals nothing). The error then appears in the notice "Mailversand gestört" (Mailer::lastError).
     *
     * If $address is attached to another account, everything is the same (pending, earlier code invalid, slot in the limits
     * reserved), only without a code: send does nothing, issued is false (only for the log, never for the response).
     *
     * @return array{pending:string, expires_at:int, issued:bool, send:\Closure(): ?string}
     * @throws AddressError INVALID, UNCHANGED (already the user's confirmed address)
     * @throws CodeLimit if a limit is reached
     */
    public function requestCode(int $uid, string $address, string $lang, string $server): array
    {
        $address = self::clean($address);
        $now = ($this->clock)();
        [$code, $slot] = $this->db->tx(static function (PDO $pdo) use ($uid, $address, $now): array {
            $user = self::row($pdo, $uid) ?? throw AuthError::of(AuthError::UNKNOWN_USER);
            if ($user['email_confirmed'] === 1 && self::same($user['email'], $address)) {
                throw new AddressError(AddressError::UNCHANGED);
            }
            // Reserved even for a taken address: otherwise the wait time of the next request would reveal that it is taken.
            $slot = CodeQuota::reserve($pdo, $uid, Codes::CONFIRM, $now);
            if (self::takenByOther($pdo, $address, $uid)) {
                Codes::drop($pdo, $uid, Codes::CONFIRM);
                $code = null;
            } else {
                $code = Codes::issue($pdo, $uid, Codes::CONFIRM, $now);
            }
            Sql::run($pdo, 'update users set email_pending = ? where id = ?', [$address, $uid]);
            return [$code, $slot];
        });
        $result = ['pending' => $address, 'expires_at' => $now + Codes::TTL, 'issued' => $code !== null];
        if ($code === null) {
            return $result + ['send' => static fn(): ?string => null];
        }
        $mailer = $this->mailer;
        $db = $this->db;
        return $result + ['send' => static function () use ($mailer, $db, $uid, $address, $lang, $server, $code, $slot): ?string {
            try {
                $mailer->send($address, MailText::get($lang, 'confirm.subject'), MailText::get($lang, 'confirm.body', [
                    'code' => Codes::format($code),
                    'minutes' => intdiv(Codes::TTL, 60),
                    'server' => $server,
                ]));
                return null;
            } catch (MailConfigError|MailError $e) {
                $db->tx(static function (PDO $pdo) use ($uid, $slot): void {
                    CodeQuota::release($pdo, $slot);
                    Codes::drop($pdo, $uid, Codes::CONFIRM);
                });
                return $e instanceof MailError ? $e->kind : 'not_configured';
            }
        }];
    }

    /**
     * Confirms the pending address with the code: it becomes the address of the account, confirmed. The old address
     * gets the notice "Adresse geändert" afterwards if it was a different one (if sending fails, this only appears in the state of mail sending).
     * Returns the new address.
     *
     * @throws AddressError WRONG_CODE (wrong, expired, used up, none outstanding; a wrong one counts as
     *         a failed attempt), TAKEN (meanwhile taken by another account; the code is then used up)
     */
    public function confirm(int $uid, string $code, string $lang, string $server): string
    {
        $now = ($this->clock)();
        $result = $this->db->tx(static function (PDO $pdo) use ($uid, $code, $now): array|string {
            $user = self::row($pdo, $uid);
            if ($user === null || !Codes::redeem($pdo, $uid, Codes::CONFIRM, $code, $now)) {
                return AddressError::WRONG_CODE;
            }
            $pending = $user['email_pending'];
            if ($pending === null) {
                // A code without a pending address does not arise; for safety like a wrong code.
                return AddressError::WRONG_CODE;
            }
            if (self::takenByOther($pdo, $pending, $uid)) {
                Sql::run($pdo, 'update users set email_pending = null where id = ?', [$uid]);
                return AddressError::TAKEN;
            }
            Sql::run($pdo, 'update users set email = ?, email_confirmed = 1, email_pending = null where id = ?', [$pending, $uid]);
            Codes::drop($pdo, $uid);
            return ['old' => $user['email'], 'address' => $pending];
        });
        if (is_string($result)) {
            throw new AddressError($result);
        }
        $this->notifyChanged($result['old'], $result['address'], 'changed.body', $lang, $server);
        return $result['address'];
    }

    /**
     * The admin sets the address of the member $uid: applies immediately, unconfirmed; pending address and open codes
     * are dropped. The old address gets the notice, if there was one. The same address (without regard to upper and
     * lower case) changes nothing: false.
     *
     * @throws AuthError UNKNOWN_USER
     * @throws AddressError INVALID, FOR_ADMIN, TAKEN
     */
    public function setByAdmin(int $uid, string $address, string $lang, string $server): bool
    {
        $address = self::clean($address);
        $result = $this->db->tx(static function (PDO $pdo) use ($uid, $address): ?array {
            $user = self::row($pdo, $uid) ?? throw AuthError::of(AuthError::UNKNOWN_USER);
            if ($user['role'] === 'admin') {
                throw new AddressError(AddressError::FOR_ADMIN);
            }
            if (self::same($user['email'], $address)) {
                return null;
            }
            if (self::takenByOther($pdo, $address, $uid)) {
                throw new AddressError(AddressError::TAKEN);
            }
            Sql::run($pdo, 'update users set email = ?, email_confirmed = 0, email_pending = null where id = ?', [$address, $uid]);
            Codes::drop($pdo, $uid);
            return ['old' => $user['email']];
        });
        if ($result === null) {
            return false;
        }
        $this->notifyChanged($result['old'], $address, 'changed_by_admin.body', $lang, $server);
        return true;
    }

    /** Trimmed, valid address. @throws AddressError INVALID */
    public static function clean(string $address): string
    {
        $address = trim($address);
        if (!Message::validAddress($address)) {
            throw new AddressError(AddressError::INVALID);
        }
        return $address;
    }

    /** Notice to the old address, if there was another; a sending error holds nothing up (Mailer notes it). */
    private function notifyChanged(?string $old, string $new, string $bodyKey, string $lang, string $server): void
    {
        if ($old === null || self::same($old, $new)) {
            return;
        }
        try {
            $this->mailer->send($old, MailText::get($lang, 'changed.subject'), MailText::get($lang, $bodyKey, ['server' => $server]));
        } catch (MailConfigError|MailError) {
            // Stands as the last error in the state of mail sending (notice for the admin); the change stays.
        }
    }

    private static function same(?string $a, string $b): bool
    {
        return $a !== null && strcasecmp($a, $b) === 0;
    }

    private static function takenByOther(PDO $pdo, string $address, int $uid): bool
    {
        $st = $pdo->prepare('select 1 from users where email = ? collate nocase and id <> ?');
        $st->bindValue(1, $address);
        $st->bindValue(2, $uid, PDO::PARAM_INT);
        $st->execute();
        return $st->fetchColumn() !== false;
    }

    /** @return array{role:string, email:?string, email_confirmed:int, email_pending:?string}|null */
    private static function row(PDO $pdo, int $uid): ?array
    {
        $st = $pdo->prepare('select role, email, email_confirmed, email_pending from users where id = ?');
        $st->bindValue(1, $uid, PDO::PARAM_INT);
        $st->execute();
        $row = $st->fetch();
        $st->closeCursor();
        if ($row === false) {
            return null;
        }
        return [
            'role' => (string) $row['role'],
            'email' => $row['email'] === null ? null : (string) $row['email'],
            'email_confirmed' => (int) $row['email_confirmed'],
            'email_pending' => $row['email_pending'] === null ? null : (string) $row['email_pending'],
        ];
    }
}
