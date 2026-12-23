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

// „Passwort vergessen?“ (Erfolgssätze 12 bis 14, 16): Code per Mail an die Adresse eines Kontos (bestätigt oder vom
// Admin gesetzt), dann neues Passwort mit dem Code. Für Mitglieder und den Admin gleich; gesperrte Konten bekommen nichts.
//
// Nichts davon verrät, ob es eine Adresse gibt: request liefert für jede gültige Adresse dieselbe Art Ergebnis, eine
// Arbeit für nach der Antwort (Http\Response::withAfter); nur bei einem passenden Konto verschickt sie den Code. Eine
// erreichte Grenze (CodeQuota, Zweck reset), ein nicht eingerichteter Versand oder ein gesperrtes Konto: keine Mail,
// dieselbe Antwort. redeem antwortet bei unbekannter Adresse wie bei falschem Code und rechnet in beiden Fällen den
// Passwort-Hash, damit auch die Dauer gleich ist. request und check („Code prüfen“) dauern immer mindestens MIN_SECONDS,
// damit die Laufzeit nicht verrät, ob es zu einer Adresse ein Konto gibt oder ein Code offen ist.
final class PasswordReset
{
    /**
     * Mindestdauer von request und check; gemessen dauert check lokal rund 5 ms, mit und ohne offenen Code etwa 0,5 ms
     * verschieden. request schreibt nur bei einem passenden Konto (Code, Platz in den Grenzen).
     */
    public const MIN_SECONDS = 0.1;

    private readonly Closure $clock;
    private readonly MinDuration $floor;

    /**
     * @param (callable(): int)|null $clock Unix-Sekunden (Standard: time())
     * @param MinDuration|null $floor Mindestdauer von request und check (Standard: MIN_SECONDS mit echter Uhr; Tests ersetzen sie)
     */
    public function __construct(private readonly Database $db, private readonly Mailer $mailer, ?callable $clock = null, ?MinDuration $floor = null)
    {
        $this->clock = $clock === null ? time(...) : Closure::fromCallable($clock);
        $this->floor = $floor ?? new MinDuration(self::MIN_SECONDS);
    }

    /**
     * Stellt einen Code für das Konto mit der Adresse $address aus, wenn es eines gibt, es nicht gesperrt ist, der Versand
     * eingerichtet ist und keine Grenze erreicht ist. Liefert die Arbeit nach der Antwort: Sie verschickt den Code (sonst
     * tut sie nichts) und liefert null oder bei gescheitertem Versand die Art des Fehlers; dann sind Code und Platz in
     * den Grenzen verworfen (gescheiterte Versände zählen nicht). Dauert für jede gültige Adresse mindestens MIN_SECONDS.
     *
     * @param ?string $server gespeicherte öffentliche Adresse des Servers für den Mailtext; null: die Mail nennt keine
     *                        (nie die Adresse aus der Anfrage: die bestimmt ohne Anmeldung jeder Fremde, M5)
     * @return Closure(): ?string
     * @throws AddressError INVALID, wenn $address keine gültige Adresse ist (verrät nichts über Konten)
     */
    public function request(string $address, string $lang, ?string $server): Closure
    {
        $address = Addresses::clean($address);
        return $this->floor->run(fn(): Closure => $this->issue($address, $lang, $server));
    }

    /** @return Closure(): ?string die Arbeit nach der Antwort (request) */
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
     * Setzt mit dem Code $code das neue Passwort des Kontos mit der Adresse $address: hebt die Sperre nach falschen
     * Anmeldungen auf, merkt den Zeitpunkt (password_reset_at), bestätigt die Adresse (Erfolgssatz 16), beendet alle
     * Web-Sitzungen des Kontos und legt eine neue an; Geräte bleiben. Danach geht an die Adresse der Hinweis „Passwort
     * geändert“ (scheitert er, steht das nur im Hinweis „Mailversand gestört“).
     *
     * Reihenfolge: Länge des Passworts (AuthError PASSWORD_TOO_SHORT, kein Fehlversuch), dann der Hash, dann Konto und
     * Code: unbekannte Adresse, gesperrtes Konto, kein, abgelaufener oder falscher Code ergeben alle AddressError
     * WRONG_CODE; ein falscher zählt als Fehlversuch (Codes::MAX_FAILURES).
     *
     * @param ?string $server wie bei request
     * @return array{uid:int,token:string,csrf:string}
     */
    public function redeem(string $address, string $code, string $password, string $lang, ?string $server, ?string $userAgent = null): array
    {
        Users::checkLength($password);
        // Auch bei unbekannter Adresse: So dauert jede Antwort gleich lang.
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
            // Steht als letzter Fehler im Stand des Mailversands (Hinweis für den Admin); das Passwort bleibt neu.
        }
        return ['uid' => $result['uid'], 'token' => $result['token'], 'csrf' => $result['csrf']];
    }

    /**
     * „Code prüfen“: Stimmt $code für das Konto mit der Adresse $address? Verbraucht den Code nicht (das tut erst
     * redeem, das ihn noch einmal prüft); ein falscher zählt als Fehlversuch wie bei redeem. Unbekannte oder ungültige
     * Adresse, gesperrtes Konto, kein, abgelaufener oder falscher Code: AddressError WRONG_CODE, für alle gleich, und
     * jeweils nach mindestens MIN_SECONDS.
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
     * Mailtext mit Serveradresse oder, ohne gespeicherte, die Fassung ohne (Schlüssel auf _no_server).
     *
     * @param array<string,int|string> $vars
     */
    private static function body(string $lang, string $key, ?string $server, array $vars = []): string
    {
        return $server === null ? MailText::get($lang, $key . '_no_server', $vars) : MailText::get($lang, $key, $vars + ['server' => $server]);
    }

    /** @return array{id:int, email:string, disabled:bool}|null das Konto mit der Adresse $address (ohne Groß/Klein) */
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
