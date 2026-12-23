<?php

declare(strict_types=1);

namespace Tokenlore\Setup;

use Tokenlore\Http\Request;

// A single, tightly limited HTTP fetch of the server to itself, for the checks of setup
// (is the data folder reachable from outside? do the rewrite rules work?).
//
// The address in the URL comes from the host header of the visitor and is therefore not trustworthy.
// So (against SSRF): a connection is NEVER made to the target from the URL, but to the server's own
// address (SERVER_ADDR and SERVER_PORT, not settable by the client; fallback 127.0.0.1 and the
// default port). The name from the URL the fetch sends along only as a host header (and as SNI name with https),
// so that the right virtual host answers. There is no DNS resolution. Further limits:
//  - only http and https in the URL, no user part, no control characters;
//  - a port in the URL (it only goes into the host header) must be the server's own port, 80 or 443;
//  - extra headers only checked (no line break, host not overwritable);
//  - exactly one request, GET, HTTP/1.0, no redirects, at most $timeout seconds for everything, only the
//    start of the response is read;
//  - the caller never shows response text or the cause of an error, only a yes/no/unclear statement.
// The encryption (tls) depends on the server (does it listen on https?), not on the address in the URL;
// the certificate is not checked (it is only about "does the address answer with the file", nothing secret is
// sent, and fresh installations often do not have a valid one yet). Limit: the fetch hits the server itself.
// If a proxy in front delivers the files itself, the fetch does not see the proxy's rules.
final class SelfFetch
{
    /** Length of the read start of the response in bytes. */
    public const HEAD_BYTES = 256;

    /** User-Agent of every fetch; SetupHandlers does not check again for such requests (no recursion). */
    public const USER_AGENT = 'tokenlore-setup';

    /**
     * @param string $address the server's own address (IP); nothing else ever results in a fetch
     * @param int $port the server's own port
     * @param bool $tls connect with TLS (the server listens on https)
     * @param float $timeout upper limit in seconds for connection and response together
     */
    public function __construct(
        private readonly string $address,
        private readonly int $port,
        private readonly bool $tls,
        private readonly float $timeout = 5.0,
    ) {
    }

    /**
     * Fetcher for a request to the server itself: SERVER_ADDR and SERVER_PORT, with unusable details 127.0.0.1 and the
     * default port (80, with https 443). https means here: the server itself spoke https (not a proxy in front).
     */
    public static function forRequest(Request $r): self
    {
        $address = filter_var($r->serverAddr, FILTER_VALIDATE_IP) !== false ? $r->serverAddr : '127.0.0.1';
        $port = $r->serverPort >= 1 && $r->serverPort <= 65535 ? $r->serverPort : ($r->https ? 443 : 80);
        return new self($address, $port, $r->https);
    }

    public function address(): string
    {
        return $this->address;
    }

    public function port(): int
    {
        return $this->port;
    }

    public function tls(): bool
    {
        return $this->tls;
    }

    /**
     * Fetches path and query of the URL at the server's own address (host from the URL only as host header).
     * null if nothing was fetched or may not be fetched (unsuitable URL, a port that is not allowed, no valid own
     * address, connection error, timeout, no readable response).
     *
     * @param array<string,string> $headers extra headers (such as Authorization for the check whether it
     *        reaches PHP); name as a token, value only printable ASCII, host and the fixed headers not overwritable
     * @return array{status:int, head:string}|null status code and first bytes of the content
     */
    public function __invoke(string $url, array $headers = []): ?array
    {
        if (preg_match('/^[\x21-\x7E]+\z/', $url) !== 1) {
            return null;
        }
        $extra = '';
        foreach ($headers as $name => $value) {
            if (preg_match('/^[A-Za-z0-9-]+\z/', (string) $name) !== 1 || preg_match('/^[\x20-\x7E]*\z/', $value) !== 1
                || in_array(strtolower((string) $name), ['host', 'user-agent', 'accept', 'connection'], true)) {
                return null;
            }
            $extra .= $name . ': ' . $value . "\r\n";
        }
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return null;
        }
        if (!in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return null;
        }
        // The port of the URL only goes into the host header; allowed are the server's own port and the default ports.
        if (isset($parts['port']) && !in_array($parts['port'], [$this->port, 80, 443], true)) {
            return null;
        }
        if (filter_var($this->address, FILTER_VALIDATE_IP) === false || $this->port < 1 || $this->port > 65535) {
            return null;
        }
        $path = ($parts['path'] ?? '') === '' ? '/' : $parts['path'];
        if (isset($parts['query'])) {
            $path .= '?' . $parts['query'];
        }
        $request = 'GET ' . $path . " HTTP/1.0\r\n"
            . 'Host: ' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . "\r\n"
            . 'User-Agent: ' . self::USER_AGENT . "\r\nAccept: */*\r\nConnection: close\r\n" . $extra . "\r\n";
        $target = ($this->tls ? 'ssl://' : 'tcp://') . (str_contains($this->address, ':') ? '[' . $this->address . ']' : $this->address) . ':' . $this->port;
        return $this->exchange($target, trim($parts['host'], '[]'), $request);
    }

    /** @return array{status:int, head:string}|null */
    private function exchange(string $target, string $sniName, string $request): ?array
    {
        $deadline = microtime(true) + $this->timeout;
        $context = stream_context_create(['ssl' => [
            'peer_name' => $sniName,
            'SNI_enabled' => true,
            'SNI_server_name' => $sniName,
            'verify_peer' => false,
            'verify_peer_name' => false,
        ]]);
        // @: failures (connection refused, timeout) are the normal case here, the return value is enough.
        $stream = @stream_socket_client($target, $errno, $errstr, $this->timeout, STREAM_CLIENT_CONNECT, $context);
        if ($stream === false) {
            return null;
        }
        try {
            if (@fwrite($stream, $request) === false) {
                return null;
            }
            $buffer = '';
            while (microtime(true) < $deadline && strlen($buffer) < 16384) {
                $remaining = max(0.01, min(1.0, $deadline - microtime(true)));
                stream_set_timeout($stream, (int) $remaining, (int) (($remaining - (int) $remaining) * 1_000_000));
                $chunk = @fread($stream, 8192);
                if ($chunk === false || ($chunk === '' && feof($stream))) {
                    break;
                }
                $buffer .= $chunk;
                $end = strpos($buffer, "\r\n\r\n");
                if ($end !== false && strlen($buffer) - $end - 4 >= self::HEAD_BYTES) {
                    break;
                }
            }
        } finally {
            fclose($stream);
        }
        $end = strpos($buffer, "\r\n\r\n");
        if ($end === false || preg_match('#^HTTP/\d(?:\.\d)?[ \t]+(\d{3})#', $buffer, $m) !== 1) {
            return null;
        }
        return ['status' => (int) $m[1], 'head' => substr($buffer, $end + 4, self::HEAD_BYTES)];
    }
}
