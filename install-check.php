<?php

declare(strict_types=1);

namespace Tokenlore;

// Check before the start (index.php loads this file before app/bootstrap.php): are all files of the package list
// install-manifest.json there and unchanged? If not, an update is in progress (files half uploaded) and index.php
// answers 503 "Update läuft" without loading app/ and without touching the database. This way no half update migrates
// the database.
//
// Deliberately without code from app/: app/ can be missing entirely or in part. So it has its own versions of things
// that already exist under app/ (data folder from config.local.php like Config\Paths, language like Http\PageText::lang,
// security headers like Http\Kernel); InstallCheckTest keeps them equal.
//
// Fast in the normal case: after a successful full check (checksum of every file) it writes a marker into the
// data folder (MARKER) with size and times of every file and the checksum of the package list. Per request it reads the
// package list (a few KB, one checksum) and compares only size and times for every file; only on a deviation
// does it recompute the checksums of the files. Without a writable data folder it checks fully every time.
//
// If this file is called directly over the web, it only defines the class and outputs nothing.
//
// The file ends without a line break on the last brace of the class: if only its last character is missing (half
// uploaded), that is a parse error and not valid PHP with a finished class (this is how index.php recognizes half files).
// Please turn off editors' appending a line break; the test testEveryTruncationOfCheckFileBlocks warns.
final class InstallCheck
{
    /** The package list in the installation folder (written by scripts/lib/DistBuilder.php). */
    public const MANIFEST = 'install-manifest.json';

    /** The marker in the data folder: size and times of the files at the last successful full check. */
    public const MARKER = 'install-check.json';

    // This file exists only in the development repo, never in the package: there everything runs without a package list (tests,
    // php -S in the repo). Not .git: an installation via Git at the host has .git too.
    public const DEV_MARK = 'phpunit.xml';

    // Text files: for the checksum CRLF counts as LF, because FTP in ASCII mode can convert line endings (unconfirmed,
    // but without this rule an installation uploaded that way would be blocked permanently). Files without an extension (VERSION)
    // count as text too, everything else (fonts, images) raw. The same rule in the build (DistBuilder loads this file)
    // and in the action (.github/scripts/packliste-pruefen.php, a test keeps the two equal).
    public const TEXT_EXTENSIONS = ['php', 'sql', 'html', 'js', 'css', 'svg', 'json'];

    /** Seconds for Retry-After and the reloading of the page. */
    public const RETRY_AFTER = 5;

    /** The page names at most this many files, then "und <n> weitere". */
    public const SHOW_FILES = 10;

    /** Code of the JSON response; the website recognizes the update in progress by it. */
    public const CODE = 'update_in_progress';

    // Like Http\Kernel::CSP and Kernel::SECURITY_HEADERS (InstallCheckTest compares them).
    public const CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; object-src 'none'; form-action 'self'";
    public const SECURITY_HEADERS = [
        'Content-Security-Policy' => self::CSP,
        'Strict-Transport-Security' => 'max-age=31536000',
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'no-referrer',
        'Cross-Origin-Opener-Policy' => 'same-origin',
        'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
    ];

    // Style of the page "Update läuft", inline: setup.css comes via app/, which is not loaded here. The CSP allows
    // exactly this text via its hash. Without colours of its own (system colours, light and dark).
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
     * Checks the installation in $installDir. problems is empty if everything fits; per entry path and kind (missing:
     * not there, changed: different checksum, broken: package list unreadable or incomplete). hashed counts the computed
     * checksums of the files (0 if the marker matched), skipped says that it is the development repo. $now (Unix time,
     * default now) only for tests: files with a status time from $now on get no marker (fullCheck).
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
     * The package list as a list of path and checksum, or null if it is missing, unreadable or incomplete. Read
     * as bytes from disk (no outdated state from OPcache).
     *
     * @return list<array{path: string, sha256: string}>|null
     */
    public static function manifestFiles(string $installDir): ?array
    {
        $bytes = @file_get_contents(rtrim($installDir, '/\\') . '/' . self::MANIFEST);
        return $bytes === false ? null : self::parseManifest($bytes);
    }

    /** SHA-256 of a file of the package by the rule at TEXT_EXTENSIONS; $path decides whether it is text. */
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
     * The data folder like Config\Paths::fromInstallDir: <install>/data or data_dir from config.local.php (relative to the
     * installation folder). null if config.local.php is faulty; run() then checks without a marker.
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
     * The response "Update läuft" (503): JSON under /api/ and /healthz, otherwise a page in the language of the request.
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

    /** Sends a response from response(); without content for HEAD. */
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
     * Language like Http\PageText::lang: ?lang=de|en, then the cookie tl_lang, then Accept-Language (German if the
     * language with the highest q is "de" or "de-…", like Http\ErrorCode::prefersGerman), otherwise English.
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
     * The path of the request behind the installation folder (/api/me, /healthz, /), from REQUEST_URI and SCRIPT_NAME, with
     * and without index.php in the path. Simpler than Http\Request, but enough for the choice between JSON and page.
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
        // Segment by segment like Http\Request: split on the raw path first, then decode, so that a %2F never becomes the
        // separator of the prefix (/index.php%2Fapi/me is one segment, not index.php plus api).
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

    // Does the marker match the disk? The package list via its checksum (from the same bytes that fullCheck reads), the
    // files only via size and times (stat). Any deviation, a missing or broken marker included, means: check fully.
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
     * Checksum of every file of the package list ($bytes: the package list already read); if everything fits, it writes the marker.
     *
     * Times have only whole seconds: a file that is written once more with the same size within the same second
     * would afterwards have the same times as in the marker. So no marker is given if there is a status time (ctime) from $now
     * on (the second in which the check begins); the next request then checks fully once more. Every later
     * change carries a status time from $now on and is noticed, even if the modification time (mtime) is set by hand
     * afterwards, because no program sets the ctime. The mtime alone does not block the marker: an FTP program with
     * a fast clock sets it into the future, and then there would never be a marker. Only an mtime exactly in the second
     * $now blocks it (the marker would otherwise not tell it apart from a later change with the same time).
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
            // Times before reading: if the file changes afterwards, its time differs from the marker the next time.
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
     * Checks the form of the package list. A truncated list is invalid JSON; paths that could lead out of the installation
     * folder make it invalid.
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

    // Relative path with "/", without empty, "." or ".." segments, backslash and null byte.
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

    // Size, modification time and status time of a file; null if it is not a file. The status time (ctime) cannot
    // be set by hand: an FTP program that takes over the modification time of the file on the computer is noticed anyway.
    private static function stamp(string $file): ?string
    {
        $stat = @stat($file);
        if ($stat === false || !is_file($file)) {
            return null;
        }
        return $stat['size'] . ':' . $stat['mtime'] . ':' . $stat['ctime'];
    }

    // Atomic: first an own temporary file, then rename. Several requests at once each write their own;
    // each is complete. Errors (data folder missing or write-protected) do not count: then simply without a marker.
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