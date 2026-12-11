<?php

declare(strict_types=1);

namespace Tokenlore;

// Prüfung vor dem Start (index.php lädt diese Datei vor app/bootstrap.php): Sind alle Dateien der Packliste
// install-manifest.json da und unverändert? Wenn nicht, läuft gerade ein Update (Dateien halb hochgeladen) und index.php
// antwortet 503 „Update läuft“, ohne app/ zu laden und ohne die Datenbank anzufassen. So stellt kein halbes Update die
// Datenbank um.
//
// Bewusst ohne Code aus app/: app/ kann ganz oder teilweise fehlen. Deshalb stehen hier eigene Fassungen von Dingen, die
// es unter app/ schon gibt (Datenordner aus config.local.php wie Config\Paths, Sprache wie Http\PageText::lang,
// Sicherheits-Header wie Http\Kernel); InstallCheckTest hält sie gleich.
//
// Schnell im Normalfall: Nach einer erfolgreichen vollen Prüfung (Prüfsumme jeder Datei) schreibt sie einen Merker in den
// Datenordner (MARKER) mit Größe und Zeiten jeder Datei und der Prüfsumme der Packliste. Je Anfrage liest sie die
// Packliste (ein paar KB, eine Prüfsumme) und vergleicht für jede Datei nur Größe und Zeiten; erst bei einer Abweichung
// rechnet sie die Prüfsummen der Dateien neu. Ohne beschreibbaren Datenordner prüft sie jedes Mal voll.
//
// Wird diese Datei direkt über das Web aufgerufen, definiert sie nur die Klasse und gibt nichts aus.
//
// Die Datei endet ohne Zeilenumbruch auf der letzten Klammer der Klasse: Fehlt ihr nur das letzte Zeichen (halb
// hochgeladen), ist das ein Parse-Fehler und kein gültiges PHP mit fertiger Klasse (index.php erkennt so halbe Dateien).
// Editoren, die einen Zeilenumbruch anhängen, bitte ausschalten; der Test testEveryTruncationOfCheckFileBlocks warnt.
final class InstallCheck
{
    /** Die Packliste im Installationsordner (geschrieben von scripts/lib/DistBuilder.php). */
    public const MANIFEST = 'install-manifest.json';

    /** Der Merker im Datenordner: Größe und Zeiten der Dateien bei der letzten erfolgreichen vollen Prüfung. */
    public const MARKER = 'install-check.json';

    // Diese Datei gibt es nur im Entwicklungs-Repo, nie im Paket: Dort läuft alles ohne Packliste (Tests, php -S im
    // Repo). Nicht .git: Eine Installation über Git beim Hoster hat auch .git.
    public const DEV_MARK = 'phpunit.xml';

    // Textdateien: Für die Prüfsumme zählt CRLF wie LF, weil FTP im ASCII-Modus Zeilenenden umwandeln kann (unbestätigt,
    // aber ohne diese Regel wäre eine so hochgeladene Installation dauerhaft gesperrt). Dateien ohne Endung (VERSION)
    // zählen auch als Text, alles andere (Schriften, Bilder) roh. Dieselbe Regel im Bau (DistBuilder lädt diese Datei)
    // und in der Action (.github/scripts/packliste-pruefen.php, ein Test hält beide gleich).
    public const TEXT_EXTENSIONS = ['php', 'sql', 'html', 'js', 'css', 'svg', 'json'];

    /** Sekunden für Retry-After und das Neuladen der Seite. */
    public const RETRY_AFTER = 5;

    /** Höchstens so viele Dateien nennt die Seite, dann „und <n> weitere“. */
    public const SHOW_FILES = 10;

    /** Code der JSON-Antwort; die Webseite erkennt daran das laufende Update. */
    public const CODE = 'update_in_progress';

    // Wie Http\Kernel::CSP und Kernel::SECURITY_HEADERS (InstallCheckTest vergleicht sie).
    public const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; object-src 'none'; form-action 'self'";
    public const SECURITY_HEADERS = [
        'Content-Security-Policy' => self::CSP,
        'Strict-Transport-Security' => 'max-age=31536000',
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'no-referrer',
        'Cross-Origin-Opener-Policy' => 'same-origin',
        'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
    ];

    // Stil der Seite „Update läuft“, inline: setup.css kommt über app/, das hier nicht geladen wird. Die CSP erlaubt
    // genau diesen Text über seinen Hash. Ohne eigene Farben (Systemfarben hell und dunkel).
    private const STYLE = 'html{color-scheme:light dark}body{font-family:system-ui,sans-serif;line-height:1.5;max-width:40rem;margin:2rem auto;padding:0 1rem}code{overflow-wrap:anywhere}';

    private const TEXTS = [
        'de' => [
            'title' => 'tokenlore: Update läuft',
            'h1' => 'Update läuft',
            'what' => 'Gerade kommt eine neue Version des tokenlore-Servers auf den Webspace. Sobald alle Dateien da sind, geht es von selbst weiter. Diese Seite lädt sich alle paar Sekunden neu.',
            'files' => 'Diese Dateien fehlen noch oder passen nicht zur neuen Version:',
            'more' => 'und {n} weitere',
            'hint' => 'Bleibt diese Seite länger stehen, lade die genannten Dateien noch einmal hoch.',
            'missing' => 'fehlt',
            'changed' => 'passt nicht',
            'broken' => 'unvollständig',
        ],
        'en' => [
            'title' => 'tokenlore: update in progress',
            'h1' => 'Update in progress',
            'what' => 'A new version of the tokenlore server is being uploaded. As soon as all files are there, everything continues on its own. This page reloads every few seconds.',
            'files' => 'These files are still missing or don’t match the new version:',
            'more' => 'and {n} more',
            'hint' => 'If this page stays for a long time, upload the files listed here again.',
            'missing' => 'missing',
            'changed' => 'doesn’t match',
            'broken' => 'incomplete',
        ],
    ];

    /**
     * Prüft die Installation in $installDir. problems ist leer, wenn alles passt; je Eintrag Pfad und Art (missing:
     * fehlt, changed: andere Prüfsumme, broken: Packliste unlesbar oder unvollständig). hashed zählt die gerechneten
     * Prüfsummen der Dateien (0, wenn der Merker passte), skipped sagt, dass es das Entwicklungs-Repo ist. $now (Unix-Zeit,
     * Standard jetzt) nur für Tests: Dateien mit Statuszeit ab $now bekommen keinen Merker (fullCheck).
     *
     * @return array{problems: list<array{path: string, kind: string}>, hashed: int, skipped: bool}
     */
    public static function run(string $installDir, ?int $now = null): array
    {
        $installDir = rtrim($installDir, '/\\');
        if (is_file($installDir . '/' . self::DEV_MARK)) {
            return ['problems' => [], 'hashed' => 0, 'skipped' => true];
        }
        $dataDir = self::dataDir($installDir);
        $now ??= time();
        $bytes = @file_get_contents($installDir . '/' . self::MANIFEST);
        if ($dataDir !== null && $bytes !== false && self::markerMatches($installDir, $dataDir, hash('sha256', $bytes))) {
            return ['problems' => [], 'hashed' => 0, 'skipped' => false];
        }
        return self::fullCheck($installDir, $dataDir, $bytes, $now) + ['skipped' => false];
    }

    /**
     * Die Packliste als Liste von Pfad und Prüfsumme, oder null, wenn sie fehlt, unlesbar oder unvollständig ist. Gelesen
     * als Bytes von der Platte (kein veralteter Stand aus OPcache).
     *
     * @return list<array{path: string, sha256: string}>|null
     */
    public static function manifestFiles(string $installDir): ?array
    {
        $bytes = @file_get_contents(rtrim($installDir, '/\\') . '/' . self::MANIFEST);
        return $bytes === false ? null : self::parseManifest($bytes);
    }

    /** SHA-256 einer Datei des Pakets nach der Regel bei TEXT_EXTENSIONS; $path entscheidet, ob es Text ist. */
    public static function fileHash(string $path, string $content): string
    {
        $name = basename($path);
        $dot = strrpos($name, '.');
        $extension = $dot === false ? '' : strtolower(substr($name, $dot + 1));
        if ($extension === '' || in_array($extension, self::TEXT_EXTENSIONS, true)) {
            $content = str_replace("\r\n", "\n", $content);
        }
        return hash('sha256', $content);
    }

    /**
     * Der Datenordner wie Config\Paths::fromInstallDir: <install>/data oder data_dir aus config.local.php (relativ zum
     * Installationsordner). null, wenn config.local.php fehlerhaft ist; dann prüft run() ohne Merker.
     */
    public static function dataDir(string $installDir): ?string
    {
        $installDir = rtrim($installDir, '/\\');
        $local = $installDir . '/config.local.php';
        if (!is_file($local)) {
            return $installDir . '/data';
        }
        try {
            $config = (static fn(string $file): mixed => require $file)($local);
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($config)) {
            return null;
        }
        if (!array_key_exists('data_dir', $config)) {
            return $installDir . '/data';
        }
        if (!is_string($config['data_dir']) || trim($config['data_dir']) === '') {
            return null;
        }
        $dir = rtrim($config['data_dir'], '/\\');
        if ($dir === '') {
            $dir = $config['data_dir'];
        }
        $absolute = $dir[0] === '/' || $dir[0] === '\\' || preg_match('/^[A-Za-z]:[\/\\\\]/', $dir) === 1;
        return $absolute ? $dir : $installDir . '/' . $dir;
    }

    /**
     * Die Antwort „Update läuft“ (503): unter /api/ und /healthz JSON, sonst eine Seite in der Sprache der Anfrage.
     *
     * @param list<array{path: string, kind: string}> $problems
     * @param array<string, mixed> $server $_SERVER
     * @param array<string, mixed> $query $_GET
     * @param array<string, mixed> $cookies $_COOKIE
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    public static function response(array $problems, array $server, array $query, array $cookies): array
    {
        $headers = self::SECURITY_HEADERS;
        $headers['Retry-After'] = (string) self::RETRY_AFTER;
        $headers['Cache-Control'] = 'no-store';
        $path = self::routePath($server);
        if ($path === '/healthz' || str_starts_with($path, '/api/')) {
            $headers['Content-Type'] = 'application/json';
            $body = json_encode(['error' => 'Update in progress', 'code' => self::CODE], JSON_THROW_ON_ERROR) . "\n";
            return ['status' => 503, 'headers' => $headers, 'body' => $body];
        }
        $headers['Content-Type'] = 'text/html; charset=utf-8';
        $headers['Content-Security-Policy'] = str_replace(
            "style-src 'self'",
            "style-src 'self' 'sha256-" . base64_encode(hash('sha256', self::STYLE, true)) . "'",
            self::CSP,
        );
        $headers['Vary'] = 'Accept-Language, Cookie';
        return ['status' => 503, 'headers' => $headers, 'body' => self::page(self::lang($server, $query, $cookies), $problems)];
    }

    /** Sendet eine Antwort aus response(); bei HEAD ohne Inhalt. */
    public static function emit(array $response, bool $withBody): void
    {
        http_response_code($response['status']);
        foreach ($response['headers'] as $name => $value) {
            header($name . ': ' . $value);
        }
        if ($withBody) {
            echo $response['body'];
        }
    }

    /**
     * Sprache wie Http\PageText::lang: ?lang=de|en, dann das Cookie tl_lang, dann Accept-Language (deutsch, wenn die
     * Sprache mit dem höchsten q „de“ oder „de-…“ ist, wie Http\ErrorCode::prefersGerman), sonst englisch.
     *
     * @param array<string, mixed> $server
     * @param array<string, mixed> $query
     * @param array<string, mixed> $cookies
     */
    public static function lang(array $server, array $query, array $cookies): string
    {
        foreach ([$query['lang'] ?? null, $cookies['tl_lang'] ?? null] as $choice) {
            if ($choice === 'de' || $choice === 'en') {
                return $choice;
            }
        }
        $accept = $server['HTTP_ACCEPT_LANGUAGE'] ?? '';
        $best = null;
        $bestQ = 0.0;
        foreach (explode(',', is_string($accept) ? $accept : '') as $part) {
            $pieces = explode(';', $part);
            $tag = strtolower(trim($pieces[0]));
            if ($tag === '') {
                continue;
            }
            $q = 1.0;
            foreach (array_slice($pieces, 1) as $param) {
                if (preg_match('/^\s*q\s*=\s*([01](?:\.\d{0,3})?)\s*\z/i', $param, $m) === 1) {
                    $q = (float) $m[1];
                }
            }
            if ($q > $bestQ) {
                $best = $tag;
                $bestQ = $q;
            }
        }
        return $best !== null && ($best === 'de' || str_starts_with($best, 'de-')) ? 'de' : 'en';
    }

    /**
     * Der Pfad der Anfrage hinter dem Installationsordner (/api/me, /healthz, /), aus REQUEST_URI und SCRIPT_NAME, mit
     * und ohne index.php im Pfad. Einfacher als Http\Request, reicht aber für die Wahl zwischen JSON und Seite.
     *
     * @param array<string, mixed> $server
     */
    public static function routePath(array $server): string
    {
        $uri = is_string($server['REQUEST_URI'] ?? null) ? $server['REQUEST_URI'] : '/';
        if (preg_match('#^[A-Za-z][A-Za-z0-9+.-]*://[^/?\#]*#', $uri, $m) === 1) {
            $uri = substr($uri, strlen($m[0]));
        }
        $rawPath = explode('?', explode('#', $uri, 2)[0], 2)[0];
        if ($rawPath === '' || $rawPath[0] !== '/') {
            $rawPath = '/' . $rawPath;
        }
        $script = is_string($server['SCRIPT_NAME'] ?? null) && $server['SCRIPT_NAME'] !== '' ? $server['SCRIPT_NAME'] : '/index.php';
        if ($script[0] !== '/') {
            $script = '/' . $script;
        }
        // Wie Http\Request segmentweise: erst am rohen Pfad trennen, dann dekodieren, damit ein %2F nie zum
        // Trenner des Präfixes wird (/index.php%2Fapi/me ist ein Segment, nicht index.php plus api).
        $decoded = array_map('rawurldecode', explode('/', $rawPath));
        $scriptSegs = explode('/', $script);
        $baseSegs = array_slice($scriptSegs, 0, -1);
        if ($decoded === $scriptSegs || (count($decoded) > count($scriptSegs) && array_slice($decoded, 0, count($scriptSegs)) === $scriptSegs)) {
            $skip = count($scriptSegs);
        } elseif (count($baseSegs) > 1 && array_slice($decoded, 0, count($baseSegs)) === $baseSegs) {
            $skip = count($baseSegs);
        } else {
            $skip = 1;
        }
        return '/' . implode('/', array_slice($decoded, $skip));
    }

    // Passt der Merker zur Platte? Die Packliste über ihre Prüfsumme (aus denselben Bytes, die fullCheck liest), die
    // Dateien nur über Größe und Zeiten (stat). Jede Abweichung, auch ein fehlender oder kaputter Merker, heißt: voll prüfen.
    private static function markerMatches(string $installDir, string $dataDir, string $manifestHash): bool
    {
        $bytes = @file_get_contents($dataDir . '/' . self::MARKER);
        if ($bytes === false) {
            return false;
        }
        $marker = json_decode($bytes, true);
        if (!is_array($marker) || !is_array($marker['manifest'] ?? null) || !is_array($marker['files'] ?? null) || $marker['files'] === []) {
            return false;
        }
        if (($marker['manifest']['sha256'] ?? null) !== $manifestHash) {
            return false;
        }
        foreach ($marker['files'] as $entry) {
            if (!is_array($entry) || !is_string($entry[0] ?? null) || self::stamp($installDir . '/' . $entry[0]) !== ($entry[1] ?? null)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Prüfsumme jeder Datei der Packliste ($bytes: die schon gelesene Packliste); passt alles, schreibt sie den Merker.
     *
     * Zeiten haben nur ganze Sekunden: Eine Datei, die in derselben Sekunde noch einmal mit gleicher Größe geschrieben
     * wird, hätte danach dieselben Zeiten wie im Merker. Deshalb bekommt kein Merker, wer eine Statuszeit (ctime) ab $now
     * hat (der Sekunde, in der die Prüfung beginnt); die nächste Anfrage prüft dann noch einmal voll. Jede spätere
     * Änderung trägt eine Statuszeit ab $now und fällt auf, auch wenn die Änderungszeit (mtime) danach von Hand gesetzt
     * wird, denn die ctime setzt kein Programm. Die mtime allein sperrt den Merker nicht: Ein FTP-Programm mit
     * vorgehender Uhr setzt sie in die Zukunft, und dann gäbe es nie einen Merker. Nur eine mtime genau in der Sekunde
     * $now sperrt ihn (der Merker würde sie sonst nicht von einer späteren Änderung mit derselben Zeit trennen).
     *
     * @return array{problems: list<array{path: string, kind: string}>, hashed: int}
     */
    private static function fullCheck(string $installDir, ?string $dataDir, string|false $bytes, int $now): array
    {
        if ($bytes === false) {
            return ['problems' => [['path' => self::MANIFEST, 'kind' => 'missing']], 'hashed' => 0];
        }
        $files = self::parseManifest($bytes);
        if ($files === null) {
            return ['problems' => [['path' => self::MANIFEST, 'kind' => 'broken']], 'hashed' => 0];
        }
        $problems = [];
        $stamps = [];
        $hashed = 0;
        $settled = true;
        foreach ($files as $file) {
            $full = $installDir . '/' . $file['path'];
            // Zeiten vor dem Lesen: Ändert sich die Datei danach, weicht ihre Zeit beim nächsten Mal vom Merker ab.
            $stamp = self::stamp($full);
            $content = $stamp === null ? false : @file_get_contents($full);
            if ($content === false) {
                $problems[] = ['path' => $file['path'], 'kind' => 'missing'];
                continue;
            }
            $hashed++;
            if (!hash_equals($file['sha256'], self::fileHash($file['path'], $content))) {
                $problems[] = ['path' => $file['path'], 'kind' => 'changed'];
                continue;
            }
            $stamps[] = [$file['path'], $stamp];
            [, $mtime, $ctime] = explode(':', $stamp);
            $settled = $settled && (int) $mtime !== $now && (int) $ctime < $now;
        }
        if ($problems === [] && $settled && $dataDir !== null) {
            self::writeMarker($dataDir, ['manifest' => ['sha256' => hash('sha256', $bytes)], 'files' => $stamps]);
        }
        return ['problems' => $problems, 'hashed' => $hashed];
    }

    /**
     * Prüft die Form der Packliste. Eine abgeschnittene Liste ist ungültiges JSON; Pfade, die aus dem Installationsordner
     * hinausführen könnten, machen sie ungültig.
     *
     * @return list<array{path: string, sha256: string}>|null
     */
    private static function parseManifest(string $bytes): ?array
    {
        $data = json_decode($bytes, true, 16);
        if (!is_array($data) || !is_string($data['version'] ?? null) || !is_array($data['files'] ?? null) || $data['files'] === []) {
            return null;
        }
        $files = [];
        $seen = [];
        foreach ($data['files'] as $entry) {
            if (!is_array($entry) || !is_string($entry['path'] ?? null) || !is_string($entry['sha256'] ?? null)) {
                return null;
            }
            $path = $entry['path'];
            if (preg_match('/^[0-9a-f]{64}$/', $entry['sha256']) !== 1 || !self::safePath($path) || isset($seen[$path])) {
                return null;
            }
            $seen[$path] = true;
            $files[] = ['path' => $path, 'sha256' => $entry['sha256']];
        }
        return $files;
    }

    // Relativer Pfad mit „/“, ohne leere, „.“- oder „..“-Segmente, Rückstrich und Nullbyte.
    private static function safePath(string $path): bool
    {
        if ($path === '' || str_contains($path, '\\') || str_contains($path, "\0") || str_contains($path, ':')) {
            return false;
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }
        return true;
    }

    // Größe, Änderungszeit und Statuszeit einer Datei; null, wenn es keine Datei ist. Die Statuszeit (ctime) lässt sich
    // nicht von Hand setzen: Ein FTP-Programm, das die Änderungszeit der Datei auf dem Rechner übernimmt, fällt trotzdem auf.
    private static function stamp(string $file): ?string
    {
        $stat = @stat($file);
        if ($stat === false || !is_file($file)) {
            return null;
        }
        return $stat['size'] . ':' . $stat['mtime'] . ':' . $stat['ctime'];
    }

    // Atomar: erst eine eigene temporäre Datei, dann umbenennen. Mehrere Anfragen zugleich schreiben je ihre eigene;
    // jede ist vollständig. Fehler (Datenordner fehlt oder schreibgeschützt) zählen nicht: dann eben ohne Merker.
    private static function writeMarker(string $dataDir, array $marker): void
    {
        if (!is_dir($dataDir)) {
            return;
        }
        $json = json_encode($marker, JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return;
        }
        $target = $dataDir . '/' . self::MARKER;
        $tmp = $target . '.tmp-' . bin2hex(random_bytes(6));
        if (@file_put_contents($tmp, $json) !== strlen($json) || !@rename($tmp, $target)) {
            @unlink($tmp);
        }
    }

    /** @param list<array{path: string, kind: string}> $problems */
    private static function page(string $lang, array $problems): string
    {
        $t = self::TEXTS[$lang];
        $e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $list = '';
        if ($problems !== []) {
            $items = '';
            foreach (array_slice($problems, 0, self::SHOW_FILES) as $problem) {
                $items .= '<li><code>' . $e($problem['path']) . '</code> (' . $e($t[$problem['kind']] ?? $problem['kind']) . ")</li>\n";
            }
            $more = count($problems) - self::SHOW_FILES;
            if ($more > 0) {
                $items .= '<li>' . $e(str_replace('{n}', (string) $more, $t['more'])) . "</li>\n";
            }
            $list = '<p>' . $e($t['files']) . "</p>\n<ul>\n" . $items . "</ul>\n<p>" . $e($t['hint']) . "</p>\n";
        }
        return "<!doctype html>\n<html lang=\"" . $lang . "\">\n<head>\n<meta charset=\"utf-8\">\n"
            . "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
            . "<meta name=\"robots\" content=\"noindex, nofollow\">\n"
            . '<meta http-equiv="refresh" content="' . self::RETRY_AFTER . "\">\n"
            . '<title>' . $e($t['title']) . "</title>\n<style>" . self::STYLE . "</style>\n</head>\n<body>\n<main>\n"
            . '<h1>' . $e($t['h1']) . "</h1>\n<p>" . $e($t['what']) . "</p>\n" . $list
            . "</main>\n</body>\n</html>\n";
    }
}