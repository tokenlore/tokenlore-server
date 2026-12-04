<?php

declare(strict_types=1);

namespace Tokenlore\Mail;

// Die geprüften Angaben aus mail.local.php (MailFile::load liest und prüft sie). Bei transport mail sind host, port,
// encryption, username und password leer bzw. 0: mail() nutzt den Versand des Hosters.
//
// from ist der sichtbare Absender (Kopfzeile From); er darf eine Adresse ohne Postfach sein (etwa tokenlore-noreply@…),
// dann kommen Antworten beim Antwortenden als Fehler zurück. bounceTo ist die Rücksendeadresse im Umschlag (MAIL FROM
// bzw. -f): Dorthin schicken Mailserver Meldungen über nicht zustellbare Mails, sie muss ein echtes Postfach sein.
final class MailConfig
{
    public const SMTP = 'smtp';
    public const PHP_MAIL = 'mail';

    public const STARTTLS = 'starttls';
    public const TLS = 'tls';

    // Prüfwert der Angaben (fingerprint): PBKDF2 statt eines einfachen Hashes, weil das Passwort darin steckt. Wer die
    // Datenbank erbeutet, soll ein schwaches SMTP-Passwort nicht mit wenigen Rechnern durchprobieren können. Mehr
    // Durchläufe kosten jede Anfrage, die den Stand des Mailversands prüft (gemessen: 20 000 ≈ 4 ms). Das Salz ist je
    // Prüfung zufällig und steht vor dem Wert: Vorberechnete Tabellen helfen nicht über mehrere erbeutete Datenbanken
    // hinweg. Es entsteht ohne Datenbank, denn die Einrichtung prüft, bevor es eine gibt.
    private const FINGERPRINT_CONTEXT = 'tokenlore-mail-settings:';
    private const FINGERPRINT_ROUNDS = 20000;
    /** Ab dieser Länge wird ein Wert in redact() auch mitten im Wort entfernt. */
    private const REDACT_ANYWHERE = 8;

    public function __construct(
        public readonly string $transport,
        public readonly string $from,
        public readonly string $bounceTo,
        public readonly string $host = '',
        public readonly int $port = 0,
        public readonly string $encryption = '',
        public readonly string $username = '',
        #[\SensitiveParameter] public readonly string $password = '',
    ) {
    }

    /**
     * Prüfwert aller Angaben samt Passwort: „<Salz, 32 Hex-Zeichen>:<PBKDF2, 64 Hex-Zeichen>“. Der Server speichert
     * ihn nach einer gelungenen Prüfung; ändert sich eine Angabe, passt er nicht mehr (matchesFingerprint), und der
     * Versand gilt wieder als nicht geprüft.
     *
     * Ohne bounceTo: Die Prüfung schickt kein MAIL FROM, eine neue Rücksendeadresse verlangt also keine neue Prüfung.
     * Die übrigen Angaben gehen in derselben Form wie vor diesem Feld ein, sonst passte nach dem Update kein
     * gespeicherter Prüfwert mehr.
     *
     * @param string|null $salt 32 Hex-Zeichen (klein); null: ein neues, zufälliges
     * @throws \InvalidArgumentException bei ungültigem Salz
     */
    public function fingerprint(?string $salt = null): string
    {
        $salt ??= bin2hex(random_bytes(16));
        if (preg_match('/^[0-9a-f]{32}\z/', $salt) !== 1) {
            throw new \InvalidArgumentException('Invalid fingerprint salt.');
        }
        $canonical = json_encode([$this->transport, $this->from, $this->host, $this->port, $this->encryption, $this->username, $this->password],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $salt . ':' . hash_pbkdf2('sha256', $canonical, self::FINGERPRINT_CONTEXT . $salt, self::FINGERPRINT_ROUNDS);
    }

    /** Passt ein gespeicherter Prüfwert zu diesen Angaben? Ein Wert in anderer Form passt nie. */
    public function matchesFingerprint(string $stored): bool
    {
        if (preg_match('/^([0-9a-f]{32}):[0-9a-f]{64}\z/', $stored, $m) !== 1) {
            return false;
        }
        return hash_equals($stored, $this->fingerprint($m[1]));
    }

    /**
     * Was der Admin sehen darf (Art, Server, Port, Absender, Rücksendeadresse): nie Benutzer oder Passwort.
     *
     * @return array{transport:string, host:?string, port:?int, encryption:?string, from:string, bounce_to:string}
     */
    public function summary(): array
    {
        $smtp = $this->transport === self::SMTP;
        return [
            'transport' => $this->transport,
            'host' => $smtp ? $this->host : null,
            'port' => $smtp ? $this->port : null,
            'encryption' => $smtp ? $this->encryption : null,
            'from' => $this->from,
            'bounce_to' => $this->bounceTo,
        ];
    }

    /**
     * Entfernt Zugangsdaten aus einem Text (Antwort des Mailservers, Fehlermeldung von PHP): Benutzer und Passwort,
     * auch Base64-kodiert, wie sie bei AUTH über die Leitung gingen. Die Meldungen sieht nur der angemeldete Admin;
     * Server und Adressen bleiben deshalb stehen. Werte unter REDACT_ANYWHERE Zeichen nur als ganzes Wort. Grenze: Ein
     * kurzes Passwort, das der Server an ein Wort geklebt zitiert, bleibt stehen.
     */
    public function redact(string $text): string
    {
        $secrets = [];
        foreach ([$this->password, $this->username] as $value) {
            if ($value !== '') {
                $secrets[] = $value;
                $secrets[] = base64_encode($value);
            }
        }
        if ($this->username !== '' || $this->password !== '') {
            $secrets[] = base64_encode("\0" . $this->username . "\0" . $this->password);
        }
        // Längste zuerst, damit kein Teil eines längeren Werts stehen bleibt.
        usort($secrets, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($secrets as $secret) {
            // Kurze Werte (etwa der Benutzer „info“) nur als ganzes Wort: sonst zerstückeln sie die Antwort
            // („…rmation“). Grenze sind Buchstaben und Ziffern in ASCII; ohne /u, damit kaputtes UTF-8 nichts verhindert.
            $text = strlen($secret) >= self::REDACT_ANYWHERE
                ? str_ireplace($secret, '…', $text)
                : (string) preg_replace('/(?<![A-Za-z0-9])' . preg_quote($secret, '/') . '(?![A-Za-z0-9])/i', '…', $text);
        }
        return $text;
    }
}
