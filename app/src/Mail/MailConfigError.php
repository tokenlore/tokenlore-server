<?php

declare(strict_types=1);

namespace Tokenlore\Mail;

// Die Datei mail.local.php fehlt oder taugt nicht. Die Meldung nennt nur den Grund, das Feld oder die Zeile, nie
// einen Wert aus der Datei (etwa das Passwort): Sie steht in Antworten der API.
final class MailConfigError extends \RuntimeException
{
    /** Die Datei gibt es nicht. */
    public const MISSING = 'missing';
    /** Die Datei lässt sich nicht lesen (Rechte). */
    public const UNREADABLE = 'unreadable';
    /** Schreibfehler (Komma, Anführungszeichen, Klammer); lineNumber nennt die Zeile. */
    public const SYNTAX = 'syntax';
    /** Die Datei beginnt nicht mit `<?php`; der Webserver gäbe den Text davor (oder alles) aus. */
    public const OUTPUT = 'output';
    /** Die Datei liefert keine Liste (`return [ … ];` fehlt). */
    public const NOT_ARRAY = 'not_array';
    /**
     * Etwas anderes als ein fester Wert: eigener PHP-Code, eine Variable in "…", Text ohne Anführungszeichen;
     * lineNumber nennt die Zeile. Ohne Zeile: Die Datei ist viel zu groß.
     */
    public const BROKEN = 'broken';
    /** Ein Feld ist unbekannt (Tippfehler im Namen); field nennt es. */
    public const UNKNOWN_FIELD = 'unknown_field';
    /** Ein Pflichtfeld fehlt oder ist leer; field nennt es. */
    public const MISSING_FIELD = 'missing_field';
    /** Ein Feld hat einen ungültigen Wert; field nennt es. */
    public const INVALID_FIELD = 'invalid_field';
    /** Ein Wert ist nicht als UTF-8 gespeichert; field und lineNumber nennen ihn (bei UTF-16 die ganze Datei: ohne field). */
    public const ENCODING = 'encoding';
    /** Ein Wert enthält einen Zeilenumbruch, Tabulator oder ein anderes Steuerzeichen; field und lineNumber nennen ihn. */
    public const CONTROL_CHAR = 'control_char';
    /** Ein Wert ist zu lang; field und lineNumber nennen ihn. */
    public const TOO_LONG = 'too_long';
    /**
     * transport 'mail', aber PHP kann die Anfrage nicht vor dem Versand abschließen (weder PHP-FPM noch LiteSpeed,
     * Http\AfterResponse::finisher); field ist 'transport'. mail() hat keine Zeitgrenze: Ohne Abschluss vorab verriete
     * die Dauer von „Passwort vergessen?“, ob es die Adresse gibt (Erfolgssatz 12). Hängt vom Server ab, nicht nur von
     * der Datei: wird bei jedem Lesen neu entschieden.
     */
    public const MAIL_NEEDS_FPM = 'mail_needs_fpm';

    // lineNumber statt line: Exception hat schon eine Eigenschaft line (die Zeile im Code, der wirft).
    public function __construct(public readonly string $reason, public readonly ?string $field = null, public readonly ?int $lineNumber = null)
    {
        parent::__construct('mail.local.php: ' . $reason . ($field === null ? '' : ' (' . $field . ')') . ($lineNumber === null ? '' : ' (line ' . $lineNumber . ')'));
    }

    /** @return array{reason:string, field:?string, line:?int} für API-Antworten */
    public function toArray(): array
    {
        return ['reason' => $this->reason, 'field' => $this->field, 'line' => $this->lineNumber];
    }
}
