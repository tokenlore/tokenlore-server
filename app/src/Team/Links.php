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

// Einladungen (Tabelle account_links, Umstellung 0010). Der Admin gibt Adresse und Sprache ein; den Link verschickt
// Team\Invitations per Mail an diese Adresse. Wer ihn öffnet, sieht die Adresse, wählt Benutzernamen und Passwort und
// ist danach angemeldet; das neue Konto hat die Adresse bestätigt.
//
// Gespeichert ist nur der Prüfwert des Tokens; das Token selbst steht nur in der Mail (Rückgabe von invite und renew).
// Ungültig wird eine Einladung durch Einlösen (Eintrag sofort gelöscht), Ablauf, Zurückziehen, „Erneut senden“ (dieselbe
// Zeile mit neuem Token) oder dadurch, dass die Adresse inzwischen an einem Konto hängt (TAKEN; festgestellt beim
// Prüfen, Einlösen, Erneut senden und in der Liste). Ungültig gewordene stehen KEEP_ENDED Sekunden in der Liste des
// Admins, danach löscht purge() sie beim nächsten Aufruf von Liste, Anlegen, Prüfen oder Einlösen, ohne Cron; „Entfernen“
// (remove) löscht sie sofort.
//
// Je Adresse (ohne Groß/Klein) gibt es höchstens eine Einladung: eine offene lehnt invite ab (LinkError INVITE_OPEN mit
// ihrer ID, die Seite weist auf „Erneut senden“ hin), eine ungültig gewordene ersetzt sie.
final class Links
{
    public const INVITE_TTL = 7 * 86400;
    /** So lange (Sekunden) steht eine ungültig gewordene Einladung noch in der Liste. */
    public const KEEP_ENDED = 7 * 86400;

    public const OPEN = 'open';
    public const EXPIRED = 'expired';
    public const REVOKED = 'revoked';
    /** Die Adresse hängt inzwischen an einem Konto. */
    public const TAKEN = 'taken';

    private const TOKEN_PATTERN = '/^[A-Za-z0-9_-]{43}\z/';

    private readonly Closure $clock;

    /** @param (callable(): int)|null $clock Unix-Sekunden (Standard: time()) */
    public function __construct(private readonly Database $db, ?callable $clock = null)
    {
        $this->clock = $clock === null ? time(...) : Closure::fromCallable($clock);
    }

    /**
     * Neue Einladung für $email (getrimmt) in der Sprache $lang. Eine ungültig gewordene Einladung derselben Adresse wird
     * ersetzt. Fehler: AddressError INVALID, TAKEN (Adresse hängt an einem Konto); LinkError INVITE_OPEN (offene
     * Einladung für diese Adresse, mit ihrer ID).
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
     * „Erneut senden“ für die Einladung $id, auch wenn sie schon ungültig ist: neues Token, volle Frist; der alte Link
     * gilt nicht mehr. Adresse und Sprache bleiben. Fehler: LinkError UNKNOWN; AddressError TAKEN, wenn die Adresse
     * inzwischen an einem Konto hängt (die Einladung gilt dann als ungültig, TAKEN).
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
        // Geworfen erst nach der Transaktion: Database::tx rollte sonst das Markieren als TAKEN zurück.
        if ($result === LinkError::UNKNOWN) {
            throw new LinkError(LinkError::UNKNOWN);
        }
        if ($result === AddressError::TAKEN) {
            throw new AddressError(AddressError::TAKEN);
        }
        return ['id' => $id, 'email' => $result['email'], 'lang' => $result['lang'], 'token' => $token, 'expires_at' => $now + self::INVITE_TTL];
    }

    /**
     * Löscht die Einladung $id, solange sie noch das Token $token trägt: die Mail mit diesem Token ging nicht raus
     * (Team\Invitations::invite). Eine inzwischen erneuerte Einladung bleibt.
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

    /** „Zurückziehen“: die offene Einladung $id gilt nicht mehr. Fehler: LinkError UNKNOWN, NOT_OPEN (schon ungültig). */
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
     * „Entfernen“: löscht die ungültig gewordene Einladung $id sofort. false, wenn es sie schon nicht mehr gibt (in einem
     * anderen Tab entfernt, aufgeräumt oder ersetzt): Das Ziel ist dann erreicht, kein Fehler. Fehler: LinkError
     * STILL_OPEN, wenn sie gilt, etwa weil sie inzwischen erneut verschickt wurde.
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
     * Alle Einladungen für die Seite Mitglieder (räumt vorher auf und markiert offene, deren Adresse inzwischen an einem
     * Konto hängt, als TAKEN), nach Anlegedatum. status: open, expired, revoked oder taken; ended_at: seit wann ungültig
     * (bei expired der Ablauf), null wenn offen. Zeiten als RFC 3339 in UTC.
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
     * Was die Seite des Links zeigt: die eingeladene Adresse. Räumt vorher auf. Fehler: LinkError GONE, für jeden
     * ungültigen oder unbekannten Link gleich; EMAIL_TAKEN, wenn die Adresse inzwischen an einem Konto hängt (die
     * Einladung ist danach ungültig).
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
     * Löst die Einladung ein: legt das Konto $username als Mitglied mit der eingeladenen Adresse an (bestätigt), löscht
     * die Einladung und legt eine Sitzung an (wie Sessions::login), alles in einer Transaktion.
     *
     * Reihenfolge: Link gültig (sonst GONE), dann Form von Name und Passwort (AuthError INVALID_USERNAME,
     * PASSWORD_TOO_SHORT), dann die Adresse (inzwischen an einem Konto: EMAIL_TAKEN, die Einladung ist danach ungültig),
     * erst dann der teure Passwort-Hash und zuletzt der Name (AuthError USERNAME_TAKEN; die Einladung bleibt gültig).
     *
     * @param string|null $userAgent Kopfzeile User-Agent für die neue Sitzung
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
            // Erneut in der Schreibtransaktion: zwei gleichzeitige Einlösungen gelingen nur einmal, und ein inzwischen
            // erneuerter, zurückgezogener oder abgelaufener Link gilt nicht mehr.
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

    /** Löscht Einladungen, die seit mindestens KEEP_ENDED Sekunden ungültig sind. */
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

    /** @return array{id:int,email:string}|null die offene Einladung zu $token; null, wenn sie nicht gilt */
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

    /** Hängt $email (ohne Groß/Klein) an einem Konto, bestätigt oder vom Admin gesetzt? */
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
