<?php

declare(strict_types=1);

namespace Tokenlore\Mail;

use Closure;
use Tokenlore\Config\Paths;
use Tokenlore\Db\Database;
use Tokenlore\Util\Time;

// Der Mailversand des Servers: liest mail.local.php erst, wenn Mail gebraucht wird (einmal je Instanz, also je
// Anfrage), prüft die Angaben beim Mailserver, verschickt und merkt sich in server_settings zwei Dinge:
//
// - mail_verified: den Prüfwert (MailConfig::fingerprint) der Angaben, mit denen die Prüfung zuletzt gelang. Passt er
//   zu den Angaben in der Datei, gilt der Versand als eingerichtet (READY). Nie das Passwort selbst.
// - mail_error: den letzten gescheiterten Versand (Art, Antwort ohne Zugangsdaten, Zeitpunkt), bis wieder eine Mail
//   rausgeht. Eine gelungene Prüfung löscht ihn nicht: Sie verschickt nichts.
//
// Den Versandweg baut eine austauschbare Fabrik (Standard: SMTP oder mail() nach der Datei); Tests setzen einen
// eigenen ein und lesen so jede Mail mit.
final class Mailer
{
    public const VERIFIED_KEY = 'mail_verified';
    public const ERROR_KEY = 'mail_error';

    /** Keine Datei mail.local.php. */
    public const MISSING = 'missing';
    /** Die Datei hat einen Fehler (MailConfigError). */
    public const INVALID = 'invalid';
    /** Die Datei ist gültig, aber mit genau diesen Angaben noch nicht erfolgreich geprüft. */
    public const UNVERIFIED = 'unverified';
    /** Eingerichtet: gültig und mit genau diesen Angaben geprüft. */
    public const READY = 'ready';

    private readonly Closure $transports;
    private readonly Closure $clock;
    private readonly ?Closure $canFinishEarly;
    private MailConfig|MailConfigError|null $loaded = null;

    /**
     * @param Database|null $db ohne Datenbank (vor der Einrichtung) merkt sich der Mailer nichts
     * @param (callable(MailConfig): Transport)|null $transports Fabrik für den Versandweg (Standard: transportFor)
     * @param (callable(): int)|null $clock Unix-Sekunden (Standard: time())
     * @param (callable(): bool)|null $canFinishEarly kann PHP die Anfrage vor dem Versand abschließen? Entscheidet, ob
     *        transport 'mail' gilt (MailFile::load; Standard: Http\AfterResponse::canFinishEarly)
     */
    public function __construct(
        private readonly Paths $paths,
        private readonly ?Database $db,
        ?callable $transports = null,
        ?callable $clock = null,
        ?callable $canFinishEarly = null,
    ) {
        $this->transports = $transports === null ? self::transportFor(...) : Closure::fromCallable($transports);
        $this->clock = $clock === null ? time(...) : Closure::fromCallable($clock);
        $this->canFinishEarly = $canFinishEarly === null ? null : Closure::fromCallable($canFinishEarly);
    }

    /** Der Versandweg zu den Angaben: SMTP oder mail(). */
    public static function transportFor(MailConfig $config): Transport
    {
        return $config->transport === MailConfig::SMTP ? new SmtpTransport($config) : new PhpMailTransport($config);
    }

    /**
     * Fabrik wie transportFor, aber SMTP mit der Zeitgrenze $seconds für den ganzen Vorgang: für Mails nach der Antwort
     * ohne Abschluss vorab (Http\AfterResponse::MAIL_SECONDS). mail() hat keine eigene Grenze; ohne Abschluss vorab
     * lässt MailFile::load es gar nicht zu, der Zweig für mail() greift hier also nicht.
     *
     * @return Closure(MailConfig): Transport
     */
    public static function transportsWithin(float $seconds): Closure
    {
        return static fn(MailConfig $config): Transport => $config->transport === MailConfig::SMTP
            ? new SmtpTransport($config, $seconds)
            : new PhpMailTransport($config);
    }

    /**
     * Die Angaben aus mail.local.php (beim ersten Aufruf gelesen).
     *
     * @throws MailConfigError
     */
    public function config(): MailConfig
    {
        if ($this->loaded === null) {
            try {
                $this->loaded = MailFile::load($this->paths, $this->canFinishEarly);
            } catch (MailConfigError $e) {
                $this->loaded = $e;
            }
        }
        if ($this->loaded instanceof MailConfigError) {
            throw $this->loaded;
        }
        return $this->loaded;
    }

    /** @return self::MISSING|self::INVALID|self::UNVERIFIED|self::READY */
    public function state(): string
    {
        try {
            $config = $this->config();
        } catch (MailConfigError $e) {
            return $e->reason === MailConfigError::MISSING ? self::MISSING : self::INVALID;
        }
        $stored = $this->setting(self::VERIFIED_KEY);
        return $stored !== null && $config->matchesFingerprint($stored) ? self::READY : self::UNVERIFIED;
    }

    public function configured(): bool
    {
        return $this->state() === self::READY;
    }

    /**
     * Prüft die Angaben beim Mailserver, ohne etwas zu verschicken, und merkt sich bei Erfolg ihren Prüfwert (mit
     * Datenbank). Gibt den Prüfwert zurück: Die Einrichtung speichert ihn selbst in der neuen Datenbank.
     *
     * @throws MailConfigError wenn die Datei fehlt oder einen Fehler hat
     * @throws MailError wenn die Prüfung scheitert
     */
    public function verify(): string
    {
        $config = $this->config();
        ($this->transports)($config)->verify();
        $fingerprint = $config->fingerprint();
        if ($this->db !== null) {
            self::storeVerified($this->db, $fingerprint);
        }
        return $fingerprint;
    }

    /** Merkt sich den Prüfwert gelungener Angaben (auch von der Einrichtung für ihre neue Datenbank genutzt). */
    public static function storeVerified(Database $db, string $fingerprint): void
    {
        self::put($db, self::VERIFIED_KEY, $fingerprint);
    }

    /**
     * Verschickt eine Mail vom Absender aus der Datei, mit bounce_to als Rücksendeadresse des Umschlags. Ein gescheiterter Versand wird gemerkt (lastError), ein
     * gelungener löscht den gemerkten Fehler.
     *
     * @throws MailConfigError wenn die Datei fehlt oder einen Fehler hat (wird nicht gemerkt: das zeigt state())
     * @throws MailError wenn der Versand scheitert
     * @throws \InvalidArgumentException bei ungültiger Adresse oder ungültigem Betreff (Programmfehler oder Eingabe)
     */
    public function send(string $to, string $subject, string $text): void
    {
        $config = $this->config();
        $now = ($this->clock)();
        $message = Message::create($config->from, $to, $subject, $text, $now, $config->bounceTo);
        try {
            ($this->transports)($config)->send($message);
        } catch (MailError $e) {
            if ($this->db !== null) {
                self::put($this->db, self::ERROR_KEY, json_encode(['kind' => $e->kind, 'detail' => $e->detail, 'at' => $now],
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
            throw $e;
        }
        if ($this->db !== null) {
            $this->db->pdo()->prepare('delete from server_settings where key = ?')->execute([self::ERROR_KEY]);
        }
    }

    /** @return array{kind:string, detail:string, at:string}|null der letzte gescheiterte Versand, at als RFC 3339 */
    public function lastError(): ?array
    {
        $raw = $this->setting(self::ERROR_KEY);
        $data = $raw === null ? null : json_decode($raw, true);
        if (!is_array($data) || !is_string($data['kind'] ?? null) || !is_string($data['detail'] ?? null) || !is_int($data['at'] ?? null)) {
            return null;
        }
        return ['kind' => $data['kind'], 'detail' => $data['detail'], 'at' => Time::isoSec($data['at'])];
    }

    /**
     * Stand für die Server-Einstellungen: state, was nicht stimmt (problem), die sichtbaren Angaben (nie Benutzer
     * oder Passwort) und der letzte gescheiterte Versand.
     *
     * @return array<string,mixed>
     */
    public function status(): array
    {
        $state = $this->state();
        $problem = null;
        $summary = ['transport' => null, 'host' => null, 'port' => null, 'encryption' => null, 'from' => null, 'bounce_to' => null];
        try {
            $summary = $this->config()->summary();
        } catch (MailConfigError $e) {
            $problem = $e->toArray();
        }
        return ['state' => $state, 'problem' => $problem] + $summary + ['last_error' => $this->lastError()];
    }

    private function setting(string $key): ?string
    {
        if ($this->db === null) {
            return null;
        }
        $st = $this->db->pdo()->prepare('select value from server_settings where key = ?');
        $st->execute([$key]);
        $value = $st->fetchColumn();
        return $value === false ? null : (string) $value;
    }

    private static function put(Database $db, string $key, string $value): void
    {
        $db->pdo()->prepare('insert into server_settings (key, value) values (?, ?) on conflict(key) do update set value = excluded.value')
            ->execute([$key, $value]);
    }
}
