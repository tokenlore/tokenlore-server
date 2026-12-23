<?php

declare(strict_types=1);

namespace Tokenlore\Email;

use Closure;
use PDO;
use Tokenlore\Auth\Password;
use Tokenlore\Auth\Sessions;
use Tokenlore\Auth\Users;
use Tokenlore\Db\Database;
use Tokenlore\Mail\MailConfigError;
use Tokenlore\Mail\MailError;
use Tokenlore\Mail\Mailer;
use Tokenlore\Mail\MailText;
use Tokenlore\Mail\Message;
use Tokenlore\Util\MinDuration;
use Tokenlore\Util\Sql;

// "Passwort vergessen?" (success criteria 12 to 14, 16): code by mail to the address of an account (confirmed or set by
// the admin), then new password with the code. Same for members and the admin; blocked accounts get nothing.
//
// None of this reveals whether an address exists: request returns the same kind of result for every valid address, one
// piece of work for after the response (Http\Response::withAfter); only for a matching account does it send the code. A
// reached limit (CodeQuota, purpose reset), sending that is not set up or a blocked account: no mail,
// same answer. redeem answers for an unknown address as for a wrong code and computes the password hash in both
// cases, so that the duration is the same too. request and check ("Code prüfen") always take at least MIN_SECONDS,
// so that the run time does not reveal whether an address has an account or a code is open.
final class PasswordReset
{
    /**
     * Minimum duration of request and check; measured, check takes about 5 ms locally, with and without an open code about
     * 0.5 ms apart. request writes only for a matching account (code, slot in the limits).
     */
    public const MIN_SECONDS = 0.1;

    private readonly Closure $clock;
    private readonly MinDuration $floor;

    /**
     * @param (callable(): int)|null $clock Unix seconds (default: time())
     * @param MinDuration|null $floor minimum duration of request and check (default: MIN_SECONDS with a real clock; tests replace it)
     */
    public function __construct(private readonly Database $db, private readonly Mailer $mailer, ?callable $clock = null, ?MinDuration $floor = null)
    {
        $this->clock = $clock === null ? time(...) : Closure::fromCallable($clock);
        $this->floor = $floor ?? new MinDuration(self::MIN_SECONDS);
    }

    /**
     * Issues a code for the account with the address $address if there is one, it is not blocked, sending is
     * set up and no limit is reached. Returns the work for after the response: it sends the code (otherwise
     * it does nothing) and returns null or, if sending failed, the kind of error; then the code and the slot in
     * the limits are discarded (failed sendings do not count). Takes at least MIN_SECONDS for every valid address.
     *
     * @param ?string $server stored public address of the server for the mail text; null: the mail names none
     *                        (never the address from the request: without sign-in, any stranger can set it, M5)
     * @return Closure(): ?string
     * @throws AddressError INVALID if $address is not a valid address (reveals nothing about accounts)
     */
    public function request(string $address, string $lang, ?string $server): Closure
    {
        $address = Addresses::clean($address);
        return $this->floor->run(fn(): Closure => $this->issue($address, $lang, $server));
    }

    /** @return Closure(): ?string the work after the response (request) */
    private function issue(string $address, string $lang, ?string $server): Closure
    {
        $nothing = static fn(): ?string => null;
        if (!$this->mailer->configured()) {
            return $nothing;
        }
        $now = ($this->clock)();
        $issued = $this->db->tx(static function (PDO $pdo) use ($address, $now): ?array {
            $user = self::account($pdo, $address);
            if ($user === null || $user['disabled']) {
                return null;
            }
            try {
                $slot = CodeQuota::reserve($pdo, $user['id'], Codes::RESET, $now);
            } catch (CodeLimit) {
                return null;
            }
            return ['uid' => $user['id'], 'email' => $user['email'], 'slot' => $slot, 'code' => Codes::issue($pdo, $user['id'], Codes::RESET, $now)];
        });
        if ($issued === null) {
            return $nothing;
        }
        $mailer = $this->mailer;
        $db = $this->db;
        return static function () use ($mailer, $db, $issued, $lang, $server): ?string {
            try {
                $mailer->send($issued['email'], MailText::get($lang, 'reset.subject'), self::body($lang, 'reset.body', $server, [
                    'code' => Codes::format($issued['code']),
                    'minutes' => intdiv(Codes::TTL, 60),
                ]));
                return null;
            } catch (MailConfigError|MailError $e) {
                $db->tx(static function (PDO $pdo) use ($issued): void {
                    CodeQuota::release($pdo, $issued['slot']);
                    Codes::drop($pdo, $issued['uid'], Codes::RESET);
                });
                return $e instanceof MailError ? $e->kind : 'not_configured';
            }
        };
    }

    /**
     * Sets the new password of the account with the address $address using the code $code: lifts the block after wrong
     * sign-ins, notes the point in time (password_reset_at), confirms the address (success criterion 16), ends all
     * web sessions of the account and creates a new one; devices stay. Afterwards the notice "Passwort
     * geändert" goes to the address (if it fails, this only appears in the notice "Mailversand gestört").
     *
     * Order: length of the password (AuthError PASSWORD_TOO_SHORT, no failed attempt), then the hash, then account and
     * code: unknown address, blocked account, no, expired or wrong code all give AddressError
     * WRONG_CODE; a wrong one counts as a failed attempt (Codes::MAX_FAILURES).
     *
     * @param ?string $server as in request
     * @return array{uid:int,token:string,csrf:string}
     */
    public function redeem(string $address, string $code, string $password, string $lang, ?string $server, ?string $userAgent = null): array
    {
        Users::checkLength($password);
        // Also for an unknown address: this way every response takes the same time.
        $hash = Password::hash($password);
        $address = trim($address);
        $now = ($this->clock)();
        $result = $this->db->tx(static function (PDO $pdo) use ($address, $code, $hash, $now, $userAgent): ?array {
            $user = Message::validAddress($address) ? self::account($pdo, $address) : null;
            if ($user === null || !Codes::redeem($pdo, $user['id'], Codes::RESET, $code, $now)) {
                return null;
            }
            Sql::run($pdo, 'update users set pw_hash = ?, failed_logins = 0, locked_until = null, password_reset_at = ?, email_confirmed = 1
                where id = ?', [$hash, $now, $user['id']]);
            Sql::run($pdo, 'delete from web_sessions where user_id = ?', [$user['id']]);
            return ['uid' => $user['id'], 'email' => $user['email']] + Sessions::open($pdo, $user['id'], $now, $userAgent);
        });
        if ($result === null) {
            throw new AddressError(AddressError::WRONG_CODE);
        }
        try {
            $this->mailer->send($result['email'], MailText::get($lang, 'password_changed.subject'),
                self::body($lang, 'password_changed.body', $server));
        } catch (MailConfigError|MailError) {
            // Stands as the last error in the state of mail sending (notice for the admin); the password stays new.
        }
        return ['uid' => $result['uid'], 'token' => $result['token'], 'csrf' => $result['csrf']];
    }

    /**
     * "Code prüfen": does $code match for the account with the address $address? Does not consume the code (only
     * redeem does, which checks it once more); a wrong one counts as a failed attempt as in redeem. Unknown or invalid
     * address, blocked account, no, expired or wrong code: AddressError WRONG_CODE, the same for all, and
     * in each case after at least MIN_SECONDS.
     */
    public function check(string $address, string $code): void
    {
        $address = trim($address);
        $now = ($this->clock)();
        $ok = $this->floor->run(fn(): bool => $this->db->tx(static function (PDO $pdo) use ($address, $code, $now): bool {
            $user = Message::validAddress($address) ? self::account($pdo, $address) : null;
            return $user !== null && Codes::check($pdo, $user['id'], Codes::RESET, $code, $now);
        }));
        if (!$ok) {
            throw new AddressError(AddressError::WRONG_CODE);
        }
    }

    /**
     * Mail text with server address or, without a stored one, the version without (key ending in _no_server).
     *
     * @param array<string,int|string> $vars
     */
    private static function body(string $lang, string $key, ?string $server, array $vars = []): string
    {
        return $server === null ? MailText::get($lang, $key . '_no_server', $vars) : MailText::get($lang, $key, $vars + ['server' => $server]);
    }

    /** @return array{id:int, email:string, disabled:bool}|null the account with the address $address (ignoring upper/lower case) */
    private static function account(PDO $pdo, string $address): ?array
    {
        $st = $pdo->prepare('select id, email, disabled_at from users where email = ? collate nocase');
        $st->execute([$address]);
        $row = $st->fetch();
        $st->closeCursor();
        if ($row === false) {
            return null;
        }
        return ['id' => (int) $row['id'], 'email' => (string) $row['email'], 'disabled' => $row['disabled_at'] !== null];
    }
}
