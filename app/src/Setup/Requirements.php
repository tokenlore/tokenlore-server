<?php

declare(strict_types=1);

namespace Tokenlore\Setup;

use Closure;
use Tokenlore\Config\Paths;
use Tokenlore\Http\PageText;

// Prüft, ob der Server die Voraussetzungen für tokenlore erfüllt, und erklärt Fehlendes in einfachen Worten.
// Die Texte erscheinen auf der Einrichtungsseite, die jeder Besucher sieht: keine Dateipfade, keine
// Feinversion von PHP.
//
// Zwei Arten von Ergebnis: Ohne die Punkte in CRITICAL läuft der Server nicht (die Einrichtung wird dann
// nicht angeboten); alles andere (HTTPS, Grenzwerte) ist eine Warnung, mit der die Einrichtung möglich bleibt.
final class Requirements
{
    // Kennungen der Prüfungen (stabil, nie angezeigt); Name und Hinweis kommen in der Sprache der Seite aus Http\PageText.
    public const PHP = 'php';
    public const SQLITE = 'ext_pdo_sqlite';
    public const JSON = 'ext_json';
    public const OPENSSL = 'ext_openssl';
    public const MBSTRING = 'ext_mbstring';
    public const CTYPE = 'ext_ctype';
    public const SODIUM = 'ext_sodium';
    public const SQLITE_VERSION = 'sqlite_version';
    public const SQLITE_JSON = 'sqlite_json';
    public const ARGON2ID = 'argon2id';
    public const DATA_DIR = 'data_dir';
    public const HTTPS = 'https';
    public const MEMORY = 'memory';
    public const TIME = 'time';
    public const POST = 'post';

    /** Ohne diese Punkte kann der Server nicht arbeiten. */
    public const CRITICAL = [
        self::PHP, self::SQLITE, self::JSON, self::OPENSSL, self::MBSTRING, self::CTYPE, self::SODIUM,
        self::SQLITE_VERSION, self::SQLITE_JSON, self::ARGON2ID, self::DATA_DIR,
    ];

    private const MIN_PHP = '8.2.0';
    // Untergrenze für SQLite (die Anfragen nutzen u. a. UPSERT und Fensterfunktionen); siehe docs/betrieb.md.
    private const MIN_SQLITE = '3.27.0';
    private const MIN_MEMORY = 128 * 1024 * 1024;
    private const MIN_TIME = 30;
    private const MIN_POST = 8 * 1024 * 1024;

    private function __construct()
    {
    }

    /**
     * @param bool $https die Seite wurde verschlüsselt aufgerufen
     * @param (callable(string): mixed)|null $env Prüffunktion für Tests. Schlüssel: php_version (string),
     *        ext:<name> (bool), argon2id (bool), writable (bool), ini:<name> (string|false)
     * @param string $lang Sprache von label und hint (de oder en)
     * @return list<array{name:string, label:string, ok:bool, hint:string}> name ist die Kennung (Konstanten oben)
     */
    public static function check(Paths $paths, bool $https, ?callable $env = null, string $lang = 'en'): array
    {
        $env = $env === null ? self::realEnv($paths) : Closure::fromCallable($env);
        $t = static fn(string $key, array $vars = []): string => PageText::get($lang, $key, $vars);
        $out = [];

        $version = (string) $env('php_version');
        $out[] = self::row(self::PHP, $t('req.php.name'), version_compare($version, self::MIN_PHP, '>='),
            $t('req.php.ok', ['version' => self::shortVersion($version)]), $t('req.php.fail', ['version' => self::shortVersion($version)]));

        foreach ([self::SQLITE => 'pdo_sqlite', self::JSON => 'json', self::OPENSSL => 'openssl', self::MBSTRING => 'mbstring', self::CTYPE => 'ctype'] as $id => $ext) {
            $why = $t('req.why.' . $ext);
            $out[] = self::row($id, $t('req.ext.name', ['ext' => $ext]), (bool) $env('ext:' . $ext),
                $t('req.ext.ok', ['why' => $why]), $t('req.ext.fail', ['ext' => $ext, 'why' => $why]));
        }

        // Sodium gehört zu PHP, lässt sich beim Hoster aber abschalten; ohne sie prüft der Server keine Signaturen.
        $out[] = self::row(self::SODIUM, $t('req.ext.name', ['ext' => 'sodium']), (bool) $env('ext:sodium'),
            $t('req.sodium.ok'), $t('req.sodium.fail'));

        $sqlite = $env('sqlite_version');
        $sqlite = is_string($sqlite) ? $sqlite : '';
        $out[] = self::row(self::SQLITE_VERSION, $t('req.sqlite_version.name'),
            $sqlite !== '' && version_compare($sqlite, self::MIN_SQLITE, '>='),
            $t('req.sqlite_version.ok', ['version' => self::shortVersion($sqlite)]),
            $sqlite === '' ? $t('req.sqlite_version.unreadable') : $t('req.sqlite_version.fail', ['version' => self::shortVersion($sqlite)]));

        $out[] = self::row(self::SQLITE_JSON, $t('req.sqlite_json.name'), (bool) $env('sqlite_json'),
            $t('req.sqlite_json.ok'), $t('req.sqlite_json.fail'));
        $out[] = self::row(self::ARGON2ID, $t('req.argon2id.name'), (bool) $env('argon2id'),
            $t('req.argon2id.ok'), $t('req.argon2id.fail'));
        $out[] = self::row(self::DATA_DIR, $t('req.data_dir.name'), (bool) $env('writable'),
            $t('req.data_dir.ok'), $t('req.data_dir.fail'));
        $out[] = self::row(self::HTTPS, $t('req.https.name'), $https, $t('req.https.ok'), $t('req.https.fail'));

        $memory = self::bytes($env('ini:memory_limit'));
        $out[] = self::row(self::MEMORY, $t('req.memory.name'), $memory !== null && $memory >= self::MIN_MEMORY,
            $t('req.memory.ok'), $t('req.memory.fail'));

        $time = $env('ini:max_execution_time');
        $seconds = is_string($time) && ctype_digit(trim($time)) ? (int) trim($time) : null;
        $out[] = self::row(self::TIME, $t('req.time.name'), $seconds !== null && ($seconds === 0 || $seconds >= self::MIN_TIME),
            $t('req.time.ok'), $t('req.time.fail'));

        $post = self::bytes($env('ini:post_max_size'));
        $out[] = self::row(self::POST, $t('req.post.name'), $post !== null && ($post === 0 || $post >= self::MIN_POST),
            $t('req.post.ok'), $t('req.post.fail'));

        return $out;
    }

    /**
     * true, wenn einer der Punkte aus CRITICAL nicht erfüllt ist. Der Server kann dann nicht eingerichtet werden.
     *
     * @param list<array{name:string, label:string, ok:bool, hint:string}> $checks
     */
    public static function blocking(array $checks): bool
    {
        foreach ($checks as $check) {
            if (!$check['ok'] && in_array($check['name'], self::CRITICAL, true)) {
                return true;
            }
        }
        return false;
    }

    /** @return array{name:string, label:string, ok:bool, hint:string} */
    private static function row(string $name, string $label, bool $ok, string $okHint, string $failHint): array
    {
        return ['name' => $name, 'label' => $label, 'ok' => $ok, 'hint' => $ok ? $okHint : $failHint];
    }

    private static function shortVersion(string $version): string
    {
        return preg_match('/^\d+\.\d+/', $version, $m) === 1 ? $m[0] : '?';
    }

    /**
     * Wert einer php.ini-Größe („128M“, „8192K“, „1G“, Bytes, „-1“ = unbegrenzt) in Bytes; null, wenn unlesbar.
     */
    private static function bytes(mixed $value): ?int
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        if ($value === '-1') {
            return PHP_INT_MAX;
        }
        if (preg_match('/^(\d+)([KMG]?)\z/i', $value, $m) !== 1) {
            return null;
        }
        $factor = ['' => 1, 'K' => 1024, 'M' => 1024 ** 2, 'G' => 1024 ** 3][strtoupper($m[2])];
        return (int) min((float) $m[1] * $factor, (float) PHP_INT_MAX);
    }

    private static function realEnv(Paths $paths): Closure
    {
        return static function (string $what) use ($paths): mixed {
            if ($what === 'php_version') {
                return PHP_VERSION;
            }
            if ($what === 'argon2id') {
                return defined('PASSWORD_ARGON2ID') && in_array('argon2id', password_algos(), true);
            }
            if ($what === 'writable') {
                return self::dataDirWritable($paths->dataDir());
            }
            if ($what === 'sqlite_version' || $what === 'sqlite_json') {
                return self::sqliteProbe($what === 'sqlite_version' ? 'select sqlite_version()' : "select json_valid('[]')");
            }
            if (str_starts_with($what, 'ext:')) {
                return extension_loaded(substr($what, 4));
            }
            if (str_starts_with($what, 'ini:')) {
                return ini_get(substr($what, 4));
            }
            throw new \LogicException('Unknown check: ' . $what);
        };
    }

    /**
     * Ergebnis einer Abfrage an eine SQLite-Datenbank im Speicher: die Version als Text, bei json_valid true/false;
     * null, wenn pdo_sqlite fehlt oder die Abfrage scheitert (etwa ohne JSON1: „no such function“).
     */
    private static function sqliteProbe(string $sql): mixed
    {
        if (!extension_loaded('pdo_sqlite')) {
            return null;
        }
        try {
            $value = (new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]))->query($sql)->fetchColumn();
        } catch (\Throwable) {
            return null;
        }
        return str_starts_with($sql, 'select json_valid') ? (int) $value === 1 : (is_string($value) ? $value : null);
    }

    // Echter Schreibversuch: is_writable() sagt unter Windows und mit ACLs oft Falsches.
    private static function dataDirWritable(string $dir): bool
    {
        if (!is_dir($dir)) {
            return false;
        }
        $file = $dir . '/.schreibtest-' . bin2hex(random_bytes(8));
        try {
            if (file_put_contents($file, 'x') === false) {
                return false;
            }
            return true;
        } catch (\Throwable) {
            return false;
        } finally {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }
}
