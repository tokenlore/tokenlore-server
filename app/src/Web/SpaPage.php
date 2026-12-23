<?php

declare(strict_types=1);

namespace Tokenlore\Web;

use Tokenlore\Http\Kernel;
use Tokenlore\Http\Request;
use Tokenlore\Http\Response;

// Serves the built SvelteKit page from the installation directory (counterpart to internal/web/web.go):
// index.html with CSP including the hashes of the inline scripts, plus if needed _app/…, favicon.svg and theme-init.js.
// Normally Apache serves the static files itself; only calls via index.php/… end up here.
final class SpaPage
{
    // Types explicitly, independent of the server's MIME mapping.
    private const TYPES = [
        'js' => 'text/javascript; charset=utf-8',
        'mjs' => 'text/javascript; charset=utf-8',
        'css' => 'text/css; charset=utf-8',
        'html' => 'text/html; charset=utf-8',
        'svg' => 'image/svg+xml',
        'woff2' => 'font/woff2',
        'json' => 'application/json',
        'ico' => 'image/x-icon',
        'png' => 'image/png',
        'webmanifest' => 'application/manifest+json',
        'txt' => 'text/plain; charset=utf-8',
    ];

    // Executable script types; everything else (application/json, importmap …) is data blocks without a hash.
    private const JS_TYPES = [
        'application/javascript', 'application/ecmascript', 'application/x-javascript', 'application/x-ecmascript',
        'text/javascript', 'text/ecmascript', 'text/javascript1.0', 'text/javascript1.1', 'text/javascript1.2',
        'text/javascript1.3', 'text/javascript1.4', 'text/javascript1.5', 'text/jscript', 'text/livescript',
        'text/x-javascript', 'text/x-ecmascript',
    ];

    // Files in the root directory that may be served (in addition everything under _app/).
    private const ROOT_FILES = ['favicon.svg', 'favicon-light.svg', 'favicon-dark.svg', 'theme-init.js'];

    /**
     * The start page: $dir/index.html with CSP (base CSP of the core, script-src extended by the hashes of the inline
     * scripts) and Cache-Control: no-cache. If the file is missing or contains a style attribute or <style>
     * (the CSP stays without unsafe-inline), it throws a RuntimeException.
     */
    public static function render(string $dir): Response
    {
        $file = $dir . '/index.html';
        $html = is_file($file) ? file_get_contents($file) : false;
        if ($html === false) {
            throw new \RuntimeException('Check the website: index.html missing in ' . $dir);
        }
        $hashes = self::scriptHashes($html);
        $csp = Kernel::CSP;
        if ($hashes !== []) {
            $csp = str_replace("script-src 'self'", "script-src 'self' '" . implode("' '", $hashes) . "'", $csp);
        }
        return self::file(hash('sha256', $html, true), 'html', 'no-cache', $html)->withHeader('Content-Security-Policy', $csp);
    }

    /**
     * An allowed static file or null. Only favicon.svg, favicon-light.svg, favicon-dark.svg, theme-init.js and files under
     * _app/ are allowed (path relative to the installation directory, without leading slash); hidden segments (".…"),
     * "..", empty segments, backslash, colon and control characters are rejected, as are symlinks leading out of
     * the allowed area. Under _app/immutable/ the file name contains a hash, there one
     * year of cache applies, otherwise no-cache.
     */
    public static function asset(string $dir, string $name): ?Response
    {
        if (!self::allowedName($name)) {
            return null;
        }
        $file = $dir . '/' . $name;
        $root = realpath($dir);
        if ($root === false || !is_file($file) || ($real = realpath($file)) === false) {
            return null;
        }
        if (str_starts_with($name, '_app/')) {
            $app = realpath($dir . '/_app');
            if ($app === false || !str_starts_with($real, $app . DIRECTORY_SEPARATOR)) {
                return null;
            }
        } elseif ($real !== $root . DIRECTORY_SEPARATOR . $name) {
            return null;
        }
        // hash_file computes the ETag in chunks; Response::send outputs the file itself with readfile. That way even
        // a large file (font, bundle) is never entirely in memory.
        $hash = @hash_file('sha256', $real, true);
        if ($hash === false) {
            return null;
        }
        $cache = str_starts_with($name, '_app/immutable/') ? 'public, max-age=31536000, immutable' : 'no-cache';
        return self::file($hash, strtolower(pathinfo($name, PATHINFO_EXTENSION)), $cache, '', $real);
    }

    /** Responds to If-None-Match with 304 (without content) if the page's ETag matches; otherwise the response stays. */
    public static function revalidate(Request $request, Response $page): Response
    {
        $etag = $page->header('ETag');
        $sent = $request->header('If-None-Match');
        if ($page->status !== 200 || $etag === null || $sent === null || !self::etagMatches($sent, $etag)) {
            return $page;
        }
        $r = new Response(304);
        foreach ($page->headerLines() as $name => $value) {
            if (strtolower($name) !== 'content-type') {
                $r = $r->withHeader($name, $value);
            }
        }
        return $r;
    }

    /**
     * Sorted, unique CSP hashes ("sha256-…") of all executable <script> without src. Data blocks
     * (type="application/json") do not need a hash. Throws on <style>, style attribute and <script>
     * without a closing tag. Reads HTML like the browser: comments, quotes in attributes.
     *
     * @return list<string>
     */
    public static function scriptHashes(string $b): array
    {
        $n = strlen($b);
        $set = [];
        $i = 0;
        while ($i < $n) {
            $lt = strpos($b, '<', $i);
            if ($lt === false) {
                break;
            }
            $i = $lt;
            if (substr($b, $i, 4) === '<!--') {
                $i = self::skipComment($b, $i + 4);
                continue;
            }
            if ($i + 1 >= $n || !self::isAlpha($b[$i + 1])) {
                $i++;
                continue;
            }
            $j = $i + 1;
            while ($j < $n && !self::isSpace($b[$j]) && $b[$j] !== '>' && $b[$j] !== '/') {
                $j++;
            }
            $tag = strtolower(substr($b, $i + 1, $j - $i - 1));
            $hasSrc = false;
            $type = '';
            // Attributes up to the closing '>' (mind the quotes).
            while ($j < $n && $b[$j] !== '>') {
                while ($j < $n && (self::isSpace($b[$j]) || $b[$j] === '/')) {
                    $j++;
                }
                $s = $j;
                while ($j < $n && !self::isSpace($b[$j]) && $b[$j] !== '=' && $b[$j] !== '>' && $b[$j] !== '/') {
                    $j++;
                }
                $attr = strtolower(substr($b, $s, $j - $s));
                while ($j < $n && self::isSpace($b[$j])) {
                    $j++;
                }
                $val = '';
                if ($j < $n && $b[$j] === '=') {
                    $j++;
                    while ($j < $n && self::isSpace($b[$j])) {
                        $j++;
                    }
                    if ($j < $n && ($b[$j] === '"' || $b[$j] === "'")) {
                        $end = strpos($b, $b[$j], $j + 1);
                        $end = $end === false ? $n : $end;
                        $val = substr($b, $j + 1, $end - $j - 1);
                        $j = $end + 1;
                    } else {
                        $vs = $j;
                        while ($j < $n && !self::isSpace($b[$j]) && $b[$j] !== '>') {
                            $j++;
                        }
                        $val = substr($b, $vs, $j - $vs);
                    }
                }
                if ($attr === 'style') {
                    throw new \RuntimeException('style attribute not allowed in the HTML (CSP without unsafe-inline)');
                }
                if ($attr === 'src') {
                    $hasSrc = $hasSrc || $tag === 'script';
                } elseif ($attr === 'type') {
                    $type = $val;
                }
            }
            $j = min($j + 1, $n); // '>'
            if ($tag === 'style') {
                throw new \RuntimeException('<style> not allowed in the HTML (CSP without unsafe-inline)');
            }
            if ($tag === 'script') {
                $end = stripos($b, '</script', $j);
                if ($end === false) {
                    throw new \RuntimeException('<script> without closing tag');
                }
                if (!$hasSrc && self::executable($type)) {
                    $set['sha256-' . base64_encode(hash('sha256', substr($b, $j, $end - $j), true))] = true;
                }
                $j = $end;
            }
            $i = $j;
        }
        $out = array_keys($set);
        sort($out, SORT_STRING);
        return $out;
    }

    /** $hash: SHA-256 of the content (raw bytes); $body in memory or $path of a file that Response outputs. */
    private static function file(string $hash, string $ext, string $cache, string $body = '', ?string $path = null): Response
    {
        $etag = '"' . rtrim(strtr(base64_encode(substr($hash, 0, 16)), '+/', '-_'), '=') . '"';
        return (new Response(200, $body, $path))
            ->withHeader('ETag', $etag)
            ->withHeader('Content-Type', self::TYPES[$ext] ?? 'application/octet-stream')
            ->withHeader('Cache-Control', $cache);
    }

    private static function allowedName(string $name): bool
    {
        if (!in_array($name, self::ROOT_FILES, true) && !str_starts_with($name, '_app/')) {
            return false;
        }
        // Control characters (including NUL), backslash and colon (drive, NTFS stream) do not occur in any file.
        if (preg_match('/[\x00-\x1F\x7F\\\\:]/', $name) === 1) {
            return false;
        }
        foreach (explode('/', $name) as $segment) {
            if ($segment === '' || $segment[0] === '.') { // empty, ".", ".." and hidden files
                return false;
            }
        }
        return true;
    }

    private static function etagMatches(string $ifNoneMatch, string $etag): bool
    {
        foreach (explode(',', $ifNoneMatch) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '*' || (str_starts_with($candidate, 'W/') ? substr($candidate, 2) : $candidate) === $etag) {
                return true;
            }
        }
        return false;
    }

    /**
     * Position after the comment whose content starts at $i. Like the browser: "<!-->" and "<!--->" are empty
     * comments, "--!>" closes as well; an open comment extends to the end.
     */
    private static function skipComment(string $b, int $i): int
    {
        if (substr($b, $i, 1) === '>') {
            return $i + 1;
        }
        if (substr($b, $i, 2) === '->') {
            return $i + 2;
        }
        $e1 = strpos($b, '-->', $i);
        $e2 = strpos($b, '--!>', $i);
        if ($e1 !== false && ($e2 === false || $e1 < $e2)) {
            return $e1 + 3;
        }
        return $e2 !== false ? $e2 + 4 : strlen($b);
    }

    // Only executable scripts are hashed: without type, empty, module or a JavaScript MIME type.
    private static function executable(string $type): bool
    {
        $t = strtolower(trim($type, " \t\n\r\f"));
        return $t === '' || $t === 'module' || in_array($t, self::JS_TYPES, true);
    }

    private static function isAlpha(string $c): bool
    {
        return ($c >= 'a' && $c <= 'z') || ($c >= 'A' && $c <= 'Z');
    }

    private static function isSpace(string $c): bool
    {
        return $c === ' ' || $c === "\t" || $c === "\n" || $c === "\r" || $c === "\f";
    }
}
