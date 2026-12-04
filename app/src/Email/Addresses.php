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

// E-Mail-Adressen der Konten (Spalten email, email_confirmed, email_pending in users, Umstellung 0009).
//
// Eigene Adresse: requestCode merkt die neue Adresse als ausstehend und schickt nach der Antwort einen Code dorthin
// (Codes, Zweck confirm; Grenzen CodeQuota); bis confirm gilt die alte weiter. Nach dem Bestätigen bekommt eine andere
// alte Adresse den Hinweis „Adresse geändert“. Ob das aktuelle Passwort nötig ist (bei schon bestätigter Adresse),
// prüft der Handler.
// Hängt die neue Adresse schon an einem anderen Konto, antwortet requestCode wie sonst, schickt aber keinen Code und
// keine Mail (I5): So lässt sich nicht ausprobieren, welche Adressen vergeben sind; bestätigen lässt sie sich nie.
//
// Der Admin setzt die Adresse eines Mitglieds direkt (setByAdmin): Sie gilt sofort, ist aber unbestätigt; das Mitglied
// bestätigt sie nach der Anmeldung wie jede andere. Jede Änderung der Adresse löscht die offenen Codes des Kontos,
// damit kein Code an eine nicht mehr gültige Adresse noch etwas freigibt.
//
// Mails gehen in der Sprache der Seite, die sie auslöst ($lang), mit der öffentlichen Adresse des Servers ($server).
final class Addresses
{
    private readonly Closure $clock;

    /** @param (callable(): int)|null $clock Unix-Sekunden (Standard: time()) */
    public function __construct(private readonly Database $db, private readonly Mailer $mailer, ?callable $clock = null)
    {
        $this->clock = $clock === null ? time(...) : Closure::fromCallable($clock);
    }

    /** @return array{address:?string, confirmed:bool, pending:?string} Adresse des Kontos (alles leer bei unbekanntem Konto) */
    public function of(int $uid): array
    {
        $row = self::row($this->db->pdo(), $uid);
        return [
            'address' => $row['email'] ?? null,
            'confirmed' => ($row['email_confirmed'] ?? 0) === 1,
            'pending' => $row['email_pending'] ?? null,
        ];
    }

    /** Die bestätigte Adresse des Kontos oder null (Testmail, Pflicht-Seite). */
    public function confirmed(int $uid): ?string
    {
        $a = $this->of($uid);
        return $a['confirmed'] ? $a['address'] : null;
    }

    /**
     * Merkt die neue eigene Adresse $address als ausstehend und stellt einen Code dafür aus; ein früherer Code zum
     * Bestätigen gilt danach nicht mehr. Verschickt wird der Code erst nach der Antwort (R4): Die Rückgabe send ist die
     * Arbeit dafür (Http\Response::withAfter). Sie liefert null oder bei gescheitertem Versand die Art des Fehlers; dann
     * ist der Code verworfen und der Platz in den Grenzen zurück, die Adresse bleibt ausstehend (wie bei einer vergebenen,
     * damit /api/me nichts verrät). Der Fehler steht danach im Hinweis „Mailversand gestört“ (Mailer::lastError).
     *
     * Hängt $address an einem anderen Konto, ist alles gleich (ausstehend, früherer Code ungültig, Platz in den Grenzen
     * belegt), nur ohne Code: send tut nichts, issued ist false (nur fürs Protokoll, nie für die Antwort).
     *
     * @return array{pending:string, expires_at:int, issued:bool, send:\Closure(): ?string}
     * @throws AddressError INVALID, UNCHANGED (schon die bestätigte eigene)
     * @throws CodeLimit wenn eine Grenze erreicht ist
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
            // Auch bei vergebener Adresse belegt: sonst verriete die Wartezeit der nächsten Anfrage, dass sie vergeben ist.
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
     * Bestätigt die ausstehende Adresse mit dem Code: Sie wird die Adresse des Kontos, bestätigt. Eine andere alte Adresse
     * bekommt danach den Hinweis „Adresse geändert“ (scheitert der Versand, steht das nur im Stand des Mailversands).
     * Liefert die neue Adresse.
     *
     * @throws AddressError WRONG_CODE (falsch, abgelaufen, verbraucht, keiner unterwegs; ein falscher zählt als
     *         Fehlversuch), TAKEN (inzwischen an ein anderes Konto vergeben; der Code ist dann verbraucht)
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
                // Ein Code ohne ausstehende Adresse entsteht nicht; zur Sicherheit wie ein falscher Code.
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
     * Der Admin setzt die Adresse des Mitglieds $uid: gilt sofort, unbestätigt; ausstehende Adresse und offene Codes
     * entfallen. Die alte Adresse bekommt den Hinweis, wenn es eine gab. Dieselbe Adresse (ohne Rücksicht auf Groß- und
     * Kleinschreibung) ändert nichts: false.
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

    /** Getrimmte, gültige Adresse. @throws AddressError INVALID */
    public static function clean(string $address): string
    {
        $address = trim($address);
        if (!Message::validAddress($address)) {
            throw new AddressError(AddressError::INVALID);
        }
        return $address;
    }

    /** Hinweis an die alte Adresse, wenn es eine andere gab; ein Fehler beim Versand hält nichts auf (Mailer merkt ihn). */
    private function notifyChanged(?string $old, string $new, string $bodyKey, string $lang, string $server): void
    {
        if ($old === null || self::same($old, $new)) {
            return;
        }
        try {
            $this->mailer->send($old, MailText::get($lang, 'changed.subject'), MailText::get($lang, $bodyKey, ['server' => $server]));
        } catch (MailConfigError|MailError) {
            // Steht als letzter Fehler im Stand des Mailversands (Hinweis für den Admin); die Änderung bleibt.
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
