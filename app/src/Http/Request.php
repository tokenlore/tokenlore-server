<?php

declare(strict_types=1);

namespace Tokenlore\Http;

use Tokenlore\RateLimit\IpKey;

// Incoming request. The path is relative to the installation (e.g. /api/me), regardless of whether the server lies in a
// subdirectory or is called via index.php/…. Immutable; the middleware attaches via withAttr().
final class Request
{
    /** Upper limit for the body that is read (post_max_size of the hosts lies below or equal to it). */
    public const MAX_READ = 16 * 1024 * 1024;

    /** @var array<string, mixed> */
    private array $attrs = [];

    /**
     * @param array<string,string> $headers names lowercased
     * @param array<string,string> $cookies
     * @param array<string,mixed> $query
     */
    public function __construct(
        public readonly string $method = 'GET',
        public readonly string $path = '/',
        public readonly array $headers = [],
        public readonly string $body = '',
        public readonly array $cookies = [],
        public readonly string $remoteAddr = '',
        public readonly bool $https = false,
        public readonly string $scriptBase = '',
        public readonly bool $viaIndexPhp = false,
        public readonly array $query = [],
        // Address exactly as delivered by the server (REQUEST_URI, with query, not decoded). The path above
        // loses e.g. the slash at the end of /sub and turns %2F into a segment separator.
        public readonly string $rawUri = '',
        // The server's own address and own port per SERVER_ADDR and SERVER_PORT (not determinable by the client,
        // unlike the Host header). The setup connects only there for its self-check.
        public readonly string $serverAddr = '',
        public readonly int $serverPort = 0,
        // The segments of the path (like path relative to the installation), not yet decoded; null for hand-built
        // requests. The router dispatches by these, so that %2F stays in the segment, see segments().
        public readonly ?array $rawSegments = null,
    ) {
    }

    /**
     * The path segments, decoded individually: %2F stays part of its segment and does not become a separator (unlike in
     * path, where everything is decoded). "/" has no segments; a slash at the end yields an empty last one.
     *
     * @return list<string>
     */
    public function segments(): array
    {
        if ($this->rawSegments !== null) {
            $segments = array_map('rawurldecode', $this->rawSegments);
        } else {
            $segments = explode('/', substr($this->path, 1));
        }
        return $segments === [''] ? [] : $segments;
    }

    /**
     * Name of the executed script. Some CGI setups append PATH_INFO to SCRIPT_NAME
     * (/sub/index.php/api/me): that is recognized when PATH_INFO is a suffix of SCRIPT_NAME (and a
     * .php script stands in front of it) or when SCRIPT_NAME does not end on .php but contains /index.php/. If SCRIPT_NAME
     * is missing, PHP_SELF applies (SCRIPT_NAME plus PATH_INFO), lastly /index.php.
     *
     * @param array<string,mixed> $server
     */
    private static function scriptName(array $server): string
    {
        $script = (string) ($server['SCRIPT_NAME'] ?? '');
        if ($script === '') {
            $script = (string) ($server['PHP_SELF'] ?? '');
        }
        if ($script === '') {
            return '/index.php';
        }
        $info = (string) ($server['PATH_INFO'] ?? '');
        if ($info !== '' && str_ends_with($script, $info)) {
            $cut = substr($script, 0, -strlen($info));
            // A PATH_INFO like /index.php behind a clean /index.php leaves nothing over that would be a script.
            if (str_ends_with($cut, '.php')) {
                return $cut;
            }
        }
        if (!str_ends_with($script, '.php') && ($i = strpos($script, '/index.php/')) !== false) {
            return substr($script, 0, $i + strlen('/index.php'));
        }
        return $script;
    }

    /**
     * The query like url.ParseQuery in the Go server: names and values only percent- and plus-decoded (no
     * array syntax a[]=1, no renaming of dot and space like with parse_str); for a duplicate name
     * the first value counts. Pairs with broken encoding or a semicolon are dropped, as in Go.
     *
     * @return array<string,string>
     */
    private static function parseQuery(string $qs): array
    {
        $out = [];
        foreach (explode('&', $qs) as $pair) {
            if ($pair === '' || str_contains($pair, ';') || preg_match('/%(?![0-9A-Fa-f]{2})/', $pair) === 1) {
                continue;
            }
            [$name, $value] = explode('=', $pair, 2) + [1 => ''];
            $name = urldecode($name);
            if (!array_key_exists($name, $out)) {
                $out[$name] = urldecode($value);
            }
        }
        return $out;
    }

    public static function fromGlobals(): self
    {
        $body = file_get_contents('php://input', false, null, 0, self::MAX_READ + 1);
        return self::fromServer($_SERVER, $body === false ? '' : $body);
    }

    /**
     * Builds the request from a $_SERVER-like array; the path comes from REQUEST_URI, so that it is independent
     * of rewriting (SCRIPT_NAME points at index.php, even when api/… was called).
     *
     * @param array<string,mixed> $server
     */
    public static function fromServer(array $server, string $body = ''): self
    {
        $uri = (string) ($server['REQUEST_URI'] ?? '/');
        // Shorten the absolute form ("GET http://host/path") to the path, discard the fragment.
        if (preg_match('#^[A-Za-z][A-Za-z0-9+.-]*://[^/?\#]*#', $uri, $m)) {
            $uri = substr($uri, strlen($m[0]));
        }
        $uri = explode('#', $uri, 2)[0];
        [$rawPath, $queryString] = explode('?', $uri, 2) + [1 => ''];
        if ($rawPath === '' || $rawPath[0] !== '/') {
            $rawPath = '/' . $rawPath;
        }
        $query = self::parseQuery($queryString);

        $script = self::scriptName($server);
        if ($script[0] !== '/') {
            $script = '/' . $script;
        }
        $base = substr($script, 0, (int) strrpos($script, '/'));

        // Segment by segment, so that %2F stays inside a segment: split on the raw path first, then decode.
        // $all starts with the empty element before the first slash.
        $all = explode('/', $rawPath);
        $decoded = array_map('rawurldecode', $all);
        $scriptSegs = explode('/', $script);
        $baseSegs = array_slice($scriptSegs, 0, -1);
        $viaIndexPhp = false;
        if ($decoded === $scriptSegs || (count($decoded) > count($scriptSegs) && array_slice($decoded, 0, count($scriptSegs)) === $scriptSegs)) {
            $viaIndexPhp = true;
            $skip = count($scriptSegs);
        } elseif ($base !== '' && array_slice($decoded, 0, count($baseSegs)) === $baseSegs) {
            $skip = count($baseSegs);
        } else {
            $skip = 1;
        }
        $path = '/' . implode('/', array_slice($decoded, $skip));
        $rawSegments = array_slice($all, $skip);

        $headers = [];
        foreach ($server as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
            } elseif ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                $headers[strtolower(str_replace('_', '-', $key))] ??= $value;
            }
        }
        // Apache passes Authorization on for CGI/FastCGI only via the redirected environment variable.
        if (!isset($headers['authorization']) && is_string($server['REDIRECT_HTTP_AUTHORIZATION'] ?? null)) {
            $headers['authorization'] = $server['REDIRECT_HTTP_AUTHORIZATION'];
        }

        $httpsVar = strtolower((string) ($server['HTTPS'] ?? ''));
        $https = ($httpsVar !== '' && $httpsVar !== 'off') || (string) ($server['SERVER_PORT'] ?? '') === '443';

        return new self(
            method: strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET')),
            path: $path,
            headers: $headers,
            body: $body,
            cookies: self::parseCookies($headers['cookie'] ?? ''),
            remoteAddr: (string) ($server['REMOTE_ADDR'] ?? ''),
            https: $https,
            scriptBase: $base,
            viaIndexPhp: $viaIndexPhp,
            query: $query,
            rawUri: (string) ($server['REQUEST_URI'] ?? ''),
            serverAddr: (string) ($server['SERVER_ADDR'] ?? ''),
            serverPort: (int) ($server['SERVER_PORT'] ?? 0),
            rawSegments: $rawSegments,
        );
    }

    /** Value of a header (name is case-insensitive) or null. */
    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function cookie(string $name): ?string
    {
        return $this->cookies[$name] ?? null;
    }

    public function attr(string $name, mixed $default = null): mixed
    {
        return $this->attrs[$name] ?? $default;
    }

    public function withAttr(string $name, mixed $value): self
    {
        $c = clone $this;
        $c->attrs[$name] = $value;
        return $c;
    }

    /** HTTPS per the server; with trustProxy, X-Forwarded-Proto counts (rightmost entry, set by your own proxy). */
    public function isHttps(bool $trustProxy): bool
    {
        if ($trustProxy) {
            $proto = strtolower(self::lastEntry($this->header('x-forwarded-proto') ?? ''));
            if ($proto === 'https' || $proto === 'http') {
                return $proto === 'https';
            }
        }
        return $this->https;
    }

    /**
     * Address of the client like ClientIP in the Go server: with trustProxy the rightmost entry of
     * X-Forwarded-For counts (set by your own proxy, forgeable values stand on the left); if it is not an IP, or
     * without trustProxy, REMOTE_ADDR applies. IPv4-in-IPv6 becomes IPv4, zones are dropped.
     */
    public function clientIp(bool $trustProxy): string
    {
        if ($trustProxy) {
            $ip = self::normalizeIp(self::lastEntry($this->header('x-forwarded-for') ?? ''));
            if ($ip !== null) {
                return $ip;
            }
        }
        $host = trim($this->remoteAddr);
        if (preg_match('/^\[([^\]]*)\](?::\d+)?\z/', $host, $m) || preg_match('/^([^:]+):\d+\z/', $host, $m)) {
            $host = $m[1];
        }
        return self::normalizeIp($host) ?? $host;
    }

    private static function lastEntry(string $list): string
    {
        $i = strrpos($list, ',');
        return trim($i === false ? $list : substr($list, $i + 1));
    }

    // Zone off, IPv4-in-IPv6 as IPv4; null for unreadable. The rules live only in IpKey.
    private static function normalizeIp(string $ip): ?string
    {
        return IpKey::normalize($ip);
    }

    /** @return array<string,string> for a duplicate name the first counts (like net/http) */
    private static function parseCookies(string $header): array
    {
        $out = [];
        foreach (explode(';', $header) as $part) {
            $eq = strpos($part, '=');
            if ($eq === false) {
                continue;
            }
            $name = trim(substr($part, 0, $eq));
            $value = trim(substr($part, $eq + 1));
            if (strlen($value) >= 2 && $value[0] === '"' && str_ends_with($value, '"')) {
                $value = substr($value, 1, -1);
            }
            if ($name !== '' && !array_key_exists($name, $out)) {
                $out[$name] = $value;
            }
        }
        return $out;
    }
}
