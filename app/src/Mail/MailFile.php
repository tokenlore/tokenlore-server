<?php

declare(strict_types=1);

namespace Tokenlore\Mail;

use Tokenlore\Config\Paths;
use Tokenlore\Http\AfterResponse;

// Reads the mail settings from <install>/mail.local.php (next to config.local.php, a PHP array as there). The
// operator creates the file via FTP or file manager; the website stores none of it. A separate file instead of
// an entry in config.local.php: config.local.php is read on every request, but a typo in the mail settings should
// never cripple sign-in, pairing or deliveries. So only whoever needs mail reads it, and the file is
// read, never executed (MailFileReader): every error in it becomes a MailConfigError with field or line.
final class MailFile
{
    public const NAME = 'mail.local.php';

    /** The allowed fields in the order of the template. */
    public const FIELDS = ['transport', 'host', 'port', 'encryption', 'username', 'password', 'from', 'bounce_to'];
    private const SMTP_FIELDS = ['host', 'port', 'encryption', 'username', 'password'];
    private const MAX_FIELD = 320;
    private const MAX_HOST = 253;
    private const MAX_ADDRESS = 254;
    /** Far above any template; keeps memory and time small if something else lies under the name. */
    private const MAX_BYTES = 262144;

    private function __construct()
    {
    }

    public static function path(Paths $paths): string
    {
        return $paths->installDir() . '/' . self::NAME;
    }

    /**
     * Reads and checks the file. transport 'mail' is only valid when PHP can finish the request before sending
     * (otherwise MailConfigError::MAIL_NEEDS_FPM).
     *
     * @param (callable(): bool)|null $canFinishEarly substitute for Http\AfterResponse::canFinishEarly (tests)
     * @throws MailConfigError when it is missing, unreadable, has an error or a field is wrong
     */
    public static function load(Paths $paths, ?callable $canFinishEarly = null): MailConfig
    {
        $config = self::parse(new MailFileReader(self::read(self::path($paths))));
        if ($config->transport === MailConfig::PHP_MAIL && !($canFinishEarly === null ? AfterResponse::canFinishEarly() : $canFinishEarly())) {
            throw new MailConfigError(MailConfigError::MAIL_NEEDS_FPM, 'transport');
        }
        return $config;
    }

    /**
     * Content of a template to copy (SMTP with STARTTLS on port 587), comments in the page's language (de or
     * en); the values are examples. Three comment lines on top (what it is for, <?php first, quotes and commas),
     * then each field with a short comment to its right; both languages say the same (tests check fields,
     * order, comments and line length). Longer explanations are on the "Set up sending mail" page
     * (field list in web/src/lib/i18n). from is an address without a mailbox, bounce_to and username the mailbox.
     */
    public static function template(string $lang = 'en'): string
    {
        // The header lines name no colors: the page highlights the example values, in the editor none of that shows.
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
        // The closing PHP tag must not stand in any of these comments: it would end the PHP part even inside a //
        // comment, and the rest of the file (password included) would be output.
        // Comment to the right of the field, aligned in columns; every line of the template, header lines too, at most
        // 95 characters, so nothing wraps (the page would otherwise scroll the template sideways).
        $keyWidth = max(array_map(static fn(string $f): int => strlen($f) + 2, array_keys($values)));
        $valueWidth = max(array_map(static fn(string $v): int => strlen($v) + 1, $values));
        $out = "<?php\n// {$c['head']}\n// {$c['tag']}\n// {$c['quotes']}\nreturn [\n";
        foreach ($values as $field => $value) {
            $out .= '    ' . str_pad("'{$field}'", $keyWidth) . ' => ' . str_pad($value . ',', $valueWidth) . " // {$c[$field]}\n";
        }
        return $out . "];\n";
    }

    /** Content of the file; restricts its permissions beforehand where that is possible. */
    private static function read(string $file): string
    {
        if (!is_file($file)) {
            throw new MailConfigError(MailConfigError::MISSING);
        }
        if (!is_readable($file)) {
            throw new MailConfigError(MailConfigError::UNREADABLE);
        }
        self::restrictToOwner($file);
        $source = @file_get_contents($file, false, null, 0, self::MAX_BYTES + 1);
        if ($source === false) {
            throw new MailConfigError(MailConfigError::UNREADABLE);
        }
        if (strlen($source) > self::MAX_BYTES) {
            throw new MailConfigError(MailConfigError::BROKEN);
        }
        return $source;
    }

    /**
     * Takes access away from other users of the server (0600), because the mailbox password is in the file in plain text;
     * tighter permissions (0400) stay. Only if the file belongs to the user PHP runs as: otherwise PHP needs the
     * permissions for others itself (as root, changing them would still work and would lock out the webserver). Unlike for the
     * database (Db\Database::tightenExisting), a failure stays without an entry in the error log, because every request
     * with a session comes past here.
     *
     * @param int|null $user replacement for the user of PHP (tests)
     * @param (callable(string, int): bool)|null $chmod replacement for chmod (tests)
     */
    public static function restrictToOwner(string $file, ?int $user = null, ?callable $chmod = null): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return;
        }
        clearstatcache(true, $file);
        $perms = @fileperms($file);
        if ($perms === false || ($perms & 0177) === 0) {
            return;
        }
        // Without the extension posix the user is unknown; then chmod decides, which only the owner may do.
        $user ??= function_exists('posix_geteuid') ? posix_geteuid() : null;
        if ($user !== null && @fileowner($file) !== $user) {
            return;
        }
        $chmod === null ? @chmod($file, 0600) : $chmod($file, 0600);
        clearstatcache(true, $file);
    }

    /** Checks the fields; the order of the messages follows the template, so the operator starts at the top. */
    private static function parse(MailFileReader $reader): MailConfig
    {
        $value = $reader->read();
        if (!is_array($value)) {
            throw new MailConfigError(MailConfigError::NOT_ARRAY);
        }
        foreach (array_keys($value) as $key) {
            if (!in_array($key, self::FIELDS, true)) {
                // Only name the field if its name is harmless; a key without a name (list) is usually a forgotten 'field' =>.
                $name = is_string($key) && preg_match('/^[A-Za-z0-9_-]{1,40}\z/', $key) === 1 ? $key : null;
                throw new MailConfigError(MailConfigError::UNKNOWN_FIELD, $name);
            }
        }
        $transport = self::text($value, 'transport', $reader);
        if ($transport !== MailConfig::SMTP && $transport !== MailConfig::PHP_MAIL) {
            throw new MailConfigError(MailConfigError::INVALID_FIELD, 'transport');
        }
        if ($transport === MailConfig::PHP_MAIL) {
            return new MailConfig($transport, self::address($value, 'from', $reader), self::address($value, 'bounce_to', $reader));
        }
        foreach (self::SMTP_FIELDS as $field) {
            if (!array_key_exists($field, $value) || $value[$field] === '' || $value[$field] === null) {
                throw new MailConfigError(MailConfigError::MISSING_FIELD, $field);
            }
        }
        $host = self::text($value, 'host', $reader, max: self::MAX_HOST);
        if (!self::validHost($host)) {
            throw new MailConfigError(MailConfigError::INVALID_FIELD, 'host');
        }
        $port = $value['port'];
        if (is_string($port)) {
            self::checkText($port, 'port', $reader);
        }
        if (is_string($port) && preg_match('/^[0-9]{1,5}\z/', $port) === 1) {
            $port = (int) $port;
        }
        if (!is_int($port) || $port < 1 || $port > 65535) {
            throw new MailConfigError(MailConfigError::INVALID_FIELD, 'port');
        }
        $encryption = self::text($value, 'encryption', $reader);
        if ($encryption !== MailConfig::STARTTLS && $encryption !== MailConfig::TLS) {
            throw new MailConfigError(MailConfigError::INVALID_FIELD, 'encryption');
        }
        $username = self::text($value, 'username', $reader, false);
        $password = self::text($value, 'password', $reader, false);
        return new MailConfig($transport, self::address($value, 'from', $reader), self::address($value, 'bounce_to', $reader), $host, $port, $encryption, $username, $password);
    }

    /**
     * Required field as text: without line break, NUL or other control characters (they would otherwise get into SMTP
     * commands). With $trim without spaces at the edges; user name and password stay exactly as they are.
     *
     * @param array<mixed> $value
     */
    private static function text(array $value, string $field, MailFileReader $reader, bool $trim = true, int $max = self::MAX_FIELD): string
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
        self::checkText($text, $field, $reader, $max);
        return $text;
    }

    /** Saved as UTF-8, without control characters, not too long; otherwise a reason that names exactly that. */
    private static function checkText(string $text, string $field, MailFileReader $reader, int $max = self::MAX_FIELD): void
    {
        $reason = match (true) {
            !mb_check_encoding($text, 'UTF-8') => MailConfigError::ENCODING,
            preg_match('/\p{Cc}/u', $text) === 1 => MailConfigError::CONTROL_CHAR,
            strlen($text) > $max => MailConfigError::TOO_LONG,
            default => null,
        };
        if ($reason !== null) {
            throw new MailConfigError($reason, $field, $reader->lineOf($field));
        }
    }

    /**
     * Required field with a mail address (from, bounce_to), checked as for header and SMTP envelope.
     *
     * @param array<mixed> $value
     */
    private static function address(array $value, string $field, MailFileReader $reader): string
    {
        $address = self::text($value, $field, $reader, max: self::MAX_ADDRESS);
        if (!Message::validAddress($address)) {
            throw new MailConfigError(MailConfigError::INVALID_FIELD, $field);
        }
        return $address;
    }

    /** Host name (also with dashes and dots) or IP address, IPv6 with or without square brackets. */
    private static function validHost(string $host): bool
    {
        $bare = str_starts_with($host, '[') && str_ends_with($host, ']') ? substr($host, 1, -1) : $host;
        if (filter_var($bare, FILTER_VALIDATE_IP) !== false) {
            return true;
        }
        return preg_match('/^(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*\.?\z/', $host) === 1;
    }
}
