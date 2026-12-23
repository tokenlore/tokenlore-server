<?php

declare(strict_types=1);

namespace Tokenlore\Mail;

// Ein Versand oder eine Prüfung beim Mailserver ist gescheitert. kind sagt, woran (die Webseite und die Einrichtung
// übersetzen ihn in Alltagssprache); detail ist die Antwort des Mailservers oder eine kurze englische Erklärung,
// ohne Zugangsdaten (MailConfig::redact) und ohne Steuerzeichen.
final class MailError extends \RuntimeException
{
    /** Keine Verbindung: Server nicht erreichbar, falscher Port, keine Antwort in der Zeit. */
    public const CONNECT = 'connect';
    /**
     * Der Mailserver antwortet, aber zu langsam: erst nach der Frist für die Begrüßung (bei 'starttls'), oder die
     * Zeitgrenze des Vorgangs lief ab, nachdem schon etwas von ihm kam. Ganz ohne Antwort bleibt es CONNECT. Ein anderer Dienst auf dem Port, der
     * erst auf den TLS-Handschlag in Klartext antwortet (etwa ein Webserver), sieht genauso aus; die Texte nennen darum
     * auch den Port.
     */
    public const SLOW = 'slow';
    /** Verschlüsselung kam nicht zustande (STARTTLS fehlt, falsche Art für den Port), ohne Zertifikatsfehler. */
    public const TLS = 'tls';
    /** Das Zertifikat des Mailservers ist ungültig oder lautet auf einen anderen Namen. */
    public const CERTIFICATE = 'certificate';
    /** Anmeldung abgelehnt (Benutzer oder Passwort falsch, keine Anmeldung angeboten). */
    public const AUTH = 'auth';
    /** Absenderadresse abgelehnt (MAIL FROM). */
    public const SENDER = 'sender';
    /** Empfängeradresse abgelehnt (RCPT TO). */
    public const RECIPIENT = 'recipient';
    /** Sonst etwas; detail nennt die Antwort des Mailservers. */
    public const OTHER = 'other';
    /** Die PHP-Funktion mail() gibt es auf diesem Server nicht (abgeschaltet). */
    public const UNAVAILABLE = 'unavailable';
    /** mail() meldet einen Fehler. */
    public const FAILED = 'failed';

    public const KINDS = [
        self::CONNECT, self::SLOW, self::TLS, self::CERTIFICATE, self::AUTH, self::SENDER, self::RECIPIENT,
        self::OTHER, self::UNAVAILABLE, self::FAILED,
    ];

    /** So lang darf detail höchstens werden (gespeichert und angezeigt). */
    private const MAX_DETAIL = 300;

    public readonly string $detail;

    public function __construct(public readonly string $kind, string $detail = '')
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new \LogicException('Unknown mail error kind: ' . $kind);
        }
        $this->detail = self::clean($detail);
        parent::__construct($kind . ($this->detail === '' ? '' : ': ' . $this->detail));
    }

    /** Ohne Steuerzeichen (Zeilen mit „ / “ verbunden), gültiges UTF-8, höchstens MAX_DETAIL Zeichen. */
    public static function clean(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = (string) preg_replace('/\s*[\r\n]+\s*/u', ' / ', trim($text));
        $text = (string) preg_replace('/[\p{Cc}\p{Cf}]/u', '', $text);
        return mb_strlen($text, 'UTF-8') > self::MAX_DETAIL ? mb_substr($text, 0, self::MAX_DETAIL - 1, 'UTF-8') . '…' : $text;
    }
}
