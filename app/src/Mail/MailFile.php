<?php

declare(strict_types=1);

namespace Tokenlore\Mail;

use Tokenlore\Config\Paths;
use Tokenlore\Http\AfterResponse;

// Liest die Mail-Einstellungen aus <install>/mail.local.php (neben config.local.php, wie dort ein PHP-Array). Der
// Betreiber legt die Datei per FTP oder Dateimanager an; die Webseite speichert nichts davon. Eine eigene Datei statt
// eines Eintrags in config.local.php: config.local.php liest jede Anfrage, ein Tippfehler in den Mail-Angaben soll
// aber nie Anmelden, Koppeln oder Lieferungen lahmlegen. Deshalb liest nur, wer Mail braucht, und jeder Fehler in der
// Datei (auch ein PHP-Syntaxfehler) wird zu einem MailConfigError mit Feld oder Zeile.
//
// Grenze: Eine Datei, die exit() aufruft oder endlos läuft, fängt das nicht ab.
final class MailFile
{
    public const NAME = 'mail.local.php';

    /** Die erlaubten Felder in der Reihenfolge der Vorlage (template). */
    public const FIELDS = ['transport', 'host', 'port', 'encryption', 'username', 'password', 'from', 'bounce_to'];
    private const SMTP_FIELDS = ['host', 'port', 'encryption', 'username', 'password'];
    private const MAX_FIELD = 320;

    private function __construct()
    {
    }

    public static function path(Paths $paths): string
    {
        return $paths->installDir() . '/' . self::NAME;
    }

    /**
     * Liest und prüft die Datei. transport 'mail' gilt nur, wenn PHP die Anfrage vor dem Versand abschließen kann
     * (sonst MailConfigError::MAIL_NEEDS_FPM).
     *
     * @param (callable(): bool)|null $canFinishEarly Ersatz für Http\AfterResponse::canFinishEarly (Tests)
     * @throws MailConfigError wenn sie fehlt, nicht lesbar ist, einen Fehler hat oder ein Feld nicht stimmt
     */
    public static function load(Paths $paths, ?callable $canFinishEarly = null): MailConfig
    {
        $config = self::parse(self::read(self::path($paths)));
        if ($config->transport === MailConfig::PHP_MAIL && !($canFinishEarly === null ? AfterResponse::canFinishEarly() : $canFinishEarly())) {
            throw new MailConfigError(MailConfigError::MAIL_NEEDS_FPM, 'transport');
        }
        return $config;
    }

    /**
     * Inhalt einer Vorlage zum Kopieren (SMTP mit STARTTLS auf Port 587), Kommentare in der Sprache der Seite (de oder
     * en); die Werte sind Beispiele. Oben drei Kommentarzeilen (wofür, <?php zuerst, Anführungszeichen und Kommas),
     * dann jedes Feld mit einem kurzen Kommentar rechts daneben; beide Sprachen sagen dasselbe (Tests prüfen Felder,
     * Reihenfolge, Kommentare und Zeilenlänge). Längere Erklärungen stehen auf der Seite „Mailversand einrichten“
     * (Feldliste in web/src/lib/i18n). from ist eine Adresse ohne Postfach, bounce_to und username das Postfach.
     */
    public static function template(string $lang = 'en'): string
    {
        // Die Kopfzeilen nennen keine Farben: Die Seite hebt die Beispielwerte hervor, im Editor ist nichts davon zu sehen.
        $c = $lang === 'de' ? [
            'head' => 'tokenlore-Mailversand. Ersetz die Beispielwerte rechts von => durch die deines Postfachs.',
            'tag' => 'Ohne <?php in der ersten Zeile ist die Datei samt Passwort im Browser lesbar.',
            'quotes' => "Lass die Anführungszeichen ' und das Komma am Zeilenende stehen.",
            'transport' => 'so lassen: Versand über dein Postfach',
            'host' => 'Postausgangsserver (SMTP) des Hosters',
            'port' => '587, sonst 465 – nennt dein Hoster',
            'encryption' => "'starttls' bei 587, 'tls' (SSL) bei 465",
            'username' => 'Benutzer des Postfachs, oft die Adresse',
            'password' => 'Passwort des Postfachs',
            'from' => 'Absender; kein echtes Postfach nötig',
            'bounce_to' => 'dein Postfach, für unzustellbare Mails',
        ] : [
            'head' => 'Mail settings for tokenlore. Replace the example values right of => with your mailbox data.',
            'tag' => '<?php must stay in the first line, or a browser can show this file, password included.',
            'quotes' => "Keep the quotes ' and the comma at the end of each line.",
            'transport' => 'keep it: sending through your mailbox',
            'host' => 'outgoing mail server (SMTP) of the host',
            'port' => '587, else 465 – your host tells you',
            'encryption' => "'starttls' for 587, 'tls' (SSL) for 465",
            'username' => 'mailbox user name, often the address',
            'password' => 'password of the mailbox',
            'from' => 'sender; no real mailbox needed',
            'bounce_to' => 'your mailbox, for undeliverable mails',
        ];
        $values = [
            'transport' => "'smtp'",
            'host' => "'mail.example.com'",
            'port' => '587',
            'encryption' => "'starttls'",
            'username' => "'tokenlore@example.com'",
            'password' => $lang === 'de' ? "'dein-passwort'" : "'your-password'",
            'from' => "'tokenlore-noreply@example.com'",
            'bounce_to' => "'tokenlore@example.com'",
        ];
        // Das schließende PHP-Tag darf in keinem dieser Kommentare stehen: Es beendete auch in einem //-Kommentar den
        // PHP-Teil, und der Rest der Datei (samt Passwort) wäre Ausgabe.
        // Kommentar rechts neben dem Feld, bündig untereinander; jede Zeile der Vorlage, auch die Kopfzeilen, höchstens
        // 95 Zeichen, damit nichts umbricht (die Seite lässt die Vorlage sonst waagerecht verschieben).
        $keyWidth = max(array_map(static fn(string $f): int => strlen($f) + 2, array_keys($values)));
        $valueWidth = max(array_map(static fn(string $v): int => strlen($v) + 1, $values));
        $out = "<?php\n// {$c['head']}\n// {$c['tag']}\n// {$c['quotes']}\nreturn [\n";
        foreach ($values as $field => $value) {
            $out .= '    ' . str_pad("'{$field}'", $keyWidth) . ' => ' . str_pad($value . ',', $valueWidth) . " // {$c[$field]}\n";
        }
        return $out . "];\n";
    }

    /** Führt die Datei aus und gibt ihren Rückgabewert; jeder Fehler wird zu einem MailConfigError. */
    private static function read(string $file): mixed
    {
        if (!is_file($file)) {
            throw new MailConfigError(MailConfigError::MISSING);
        }
        if (!is_readable($file)) {
            throw new MailConfigError(MailConfigError::UNREADABLE);
        }
        // Ohne das läse PHP mit OPcache nach einer Änderung per FTP noch die alte Fassung („Erneut prüfen“ sähe sie nicht).
        if (function_exists('opcache_invalidate')) {
            try {
                @opcache_invalidate($file, true);
            } catch (\Throwable) {
                // opcache.restrict_api kann das verbieten; dann gilt die Wartezeit von OPcache.
            }
        }
        ob_start();
        try {
            // Eigener Gültigkeitsbereich: die Datei sieht keine Variablen von hier.
            $value = (static fn(string $f): mixed => require $f)($file);
        } catch (\ParseError $e) {
            // Nie $e->getMessage(): sie zitiert oft ein Stück der Datei.
            throw new MailConfigError(MailConfigError::SYNTAX, null, $e->getLine());
        } catch (\Throwable $e) {
            throw new MailConfigError(MailConfigError::BROKEN, null, self::samePath($e->getFile(), $file) ? $e->getLine() : null);
        } finally {
            // Die Ausgabe (etwa der ganze Inhalt, wenn <?php fehlt) erreicht nie den Browser.
            $output = (string) ob_get_clean();
        }
        if ($output !== '') {
            throw new MailConfigError(MailConfigError::OUTPUT);
        }
        return $value;
    }

    /** Prüft die Felder; die Reihenfolge der Meldungen folgt der Vorlage, damit der Betreiber oben anfängt. */
    private static function parse(mixed $value): MailConfig
    {
        if (!is_array($value)) {
            throw new MailConfigError(MailConfigError::NOT_ARRAY);
        }
        foreach (array_keys($value) as $key) {
            if (!in_array($key, self::FIELDS, true)) {
                // Nur einen harmlosen Namen nennen; ein Schlüssel ohne Namen (Liste) ist meist ein vergessenes 'feld' =>.
                $name = is_string($key) && preg_match('/^[A-Za-z0-9_-]{1,40}\z/', $key) === 1 ? $key : null;
                throw new MailConfigError(MailConfigError::UNKNOWN_FIELD, $name);
            }
        }
        $transport = self::text($value, 'transport');
        if ($transport !== MailConfig::SMTP && $transport !== MailConfig::PHP_MAIL) {
            throw new MailConfigError(MailConfigError::INVALID_FIELD, 'transport');
        }
        if ($transport === MailConfig::PHP_MAIL) {
            return new MailConfig($transport, self::address($value, 'from'), self::address($value, 'bounce_to'));
        }
        foreach (self::SMTP_FIELDS as $field) {
            if (!array_key_exists($field, $value) || $value[$field] === '' || $value[$field] === null) {
                throw new MailConfigError(MailConfigError::MISSING_FIELD, $field);
            }
        }
        $host = self::text($value, 'host');
        if (!self::validHost($host)) {
            throw new MailConfigError(MailConfigError::INVALID_FIELD, 'host');
        }
        $port = $value['port'];
        if (is_string($port) && preg_match('/^[0-9]{1,5}\z/', $port) === 1) {
            $port = (int) $port;
        }
        if (!is_int($port) || $port < 1 || $port > 65535) {
            throw new MailConfigError(MailConfigError::INVALID_FIELD, 'port');
        }
        $encryption = self::text($value, 'encryption');
        if ($encryption !== MailConfig::STARTTLS && $encryption !== MailConfig::TLS) {
            throw new MailConfigError(MailConfigError::INVALID_FIELD, 'encryption');
        }
        $username = self::text($value, 'username', false);
        $password = self::text($value, 'password', false);
        return new MailConfig($transport, self::address($value, 'from'), self::address($value, 'bounce_to'), $host, $port, $encryption, $username, $password);
    }

    /**
     * Pflichtfeld als Text: ohne Zeilenumbruch, NUL oder andere Steuerzeichen (sie gingen sonst in SMTP-Befehle).
     * Mit $trim ohne Leerzeichen am Rand; Benutzer und Passwort bleiben genau so, wie sie dastehen.
     *
     * @param array<mixed> $value
     */
    private static function text(array $value, string $field, bool $trim = true): string
    {
        if (!array_key_exists($field, $value) || $value[$field] === null || $value[$field] === '') {
            throw new MailConfigError(MailConfigError::MISSING_FIELD, $field);
        }
        $text = $value[$field];
        if (!is_string($text)) {
            throw new MailConfigError(MailConfigError::INVALID_FIELD, $field);
        }
        $text = $trim ? trim($text) : $text;
        if ($text === '') {
            throw new MailConfigError(MailConfigError::MISSING_FIELD, $field);
        }
        if (strlen($text) > self::MAX_FIELD || !mb_check_encoding($text, 'UTF-8') || preg_match('/[\p{Cc}]/u', $text) === 1) {
            throw new MailConfigError(MailConfigError::INVALID_FIELD, $field);
        }
        return $text;
    }

    /**
     * Pflichtfeld mit einer Mail-Adresse (from, bounce_to), geprüft wie für Kopfzeile und SMTP-Umschlag.
     *
     * @param array<mixed> $value
     */
    private static function address(array $value, string $field): string
    {
        $address = self::text($value, $field);
        if (!Message::validAddress($address)) {
            throw new MailConfigError(MailConfigError::INVALID_FIELD, $field);
        }
        return $address;
    }

    /** Rechnername (auch mit Bindestrichen und Punkten) oder IP-Adresse, IPv6 mit oder ohne eckige Klammern. */
    private static function validHost(string $host): bool
    {
        $bare = str_starts_with($host, '[') && str_ends_with($host, ']') ? substr($host, 1, -1) : $host;
        if (filter_var($bare, FILTER_VALIDATE_IP) !== false) {
            return true;
        }
        return strlen($host) <= 253
            && preg_match('/^(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*\.?\z/', $host) === 1;
    }

    private static function samePath(string $a, string $b): bool
    {
        $real = static fn(string $p): string => realpath($p) ?: $p;
        return $real($a) === $real($b);
    }
}
