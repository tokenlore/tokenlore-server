<?php

declare(strict_types=1);

namespace Tokenlore\Mail;

// Sending over SMTP with a small client of its own (no Composer, no outside library): connection with
// stream_socket_client, encryption always (STARTTLS, usually port 587, or TLS from the start, usually 465), the
// certificate is checked against the system's certificates and the name of the server, login with AUTH PLAIN or
// LOGIN. A time limit applies to the whole operation, well below max_execution_time (30 s); every error becomes a
// MailError with kind and the response of the mail server without credentials.
//
// Warnings from PHP (connection, TLS) are caught by a separate error handler for the duration of the operation: they
// reveal whether the certificate was the problem, and must not reach the caller as an exception without a kind.
final class SmtpTransport implements Transport
{
    /** Default for the whole operation in seconds. */
    public const TIMEOUT = 20.0;
    /** At most this long for setting up the connection. */
    private const CONNECT_TIMEOUT = 10.0;
    /**
     * At most this long (and at most half of the remaining time) for the greeting with 'starttls'. If it does not
     * come, the server is usually waiting for a TLS handshake (port 465 with 'starttls'); the other half stays for the
     * probe whether it speaks TLS. Usual servers greet in milliseconds, some after a pause of a few seconds.
     */
    private const GREETING_TIMEOUT = 8.0;
    /** Protection against a server that sends lines endlessly. */
    private const MAX_REPLY_LINES = 100;
    /** Protection against a line without an end (bytes); RFC 5321 allows 512. */
    private const MAX_LINE = 2048;

    /** @var resource|null */
    private $socket = null;
    private float $deadline = 0.0;
    /** @var list<string> warnings from PHP during the operation */
    private array $warnings = [];
    /** Has the server answered yet? Before that, every failure counts as "no connection". */
    private bool $greeted = false;
    /** Has anything come from the server yet (a TLS handshake included)? After that, a timeout is SLOW instead of CONNECT. */
    private bool $heard = false;
    /** Read, but not a whole line yet or not needed yet (readLine). */
    private string $buffer = '';
    /** How long greetingArrives last waited for the greeting (seconds), for the SLOW message. */
    private float $greetingWait = 0.0;

    /**
     * @param float $timeout seconds for the whole operation (connection to QUIT)
     * @param array<string,mixed> $tlsExtra extra ssl options, only for tests (cafile of a test certificate);
     *        the check of the certificate and of the name cannot be switched off with them
     */
    public function __construct(
        private readonly MailConfig $config,
        private readonly float $timeout = self::TIMEOUT,
        private readonly array $tlsExtra = [],
    ) {
        if ($config->transport !== MailConfig::SMTP) {
            throw new \LogicException('SmtpTransport needs an SMTP configuration.');
        }
    }

    public function verify(): void
    {
        $this->run(function (): void {
            $this->quit();
        });
    }

    public function send(Message $message): void
    {
        $this->run(function () use ($message): void {
            // Envelope with the return address: messages about undeliverable mails go there, not to from.
            $this->expect('MAIL FROM:<' . $message->bounceTo . '>', [250], MailError::SENDER);
            $this->expect('RCPT TO:<' . $message->to . '>', [250, 251], MailError::RECIPIENT);
            $this->expect('DATA', [354], MailError::OTHER);
            $this->write(self::dotStuff($message->toString()) . ".\r\n");
            $this->reply([250], MailError::OTHER);
            $this->quit();
        });
    }

    /** Connect, encrypt, log in, then $then; the connection is closed in any case. */
    private function run(\Closure $then): void
    {
        $this->deadline = microtime(true) + $this->timeout;
        $this->warnings = [];
        $this->greeted = false;
        $this->heard = false;
        $this->buffer = '';
        set_error_handler(function (int $severity, string $message): bool {
            $this->warnings[] = $message;
            return true;
        });
        try {
            $this->connect();
            $this->login($this->secure());
            $then();
        } finally {
            restore_error_handler();
            if (is_resource($this->socket)) {
                fclose($this->socket);
            }
            $this->socket = null;
        }
    }

    private function connect(): void
    {
        $host = $this->config->host;
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $host = '[' . $host . ']';
        }
        $peer = trim($this->config->host, '[]');
        // Required values last: tlsExtra (tests) cannot override them.
        $ssl = array_replace($this->tlsExtra, [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'peer_name' => rtrim($peer, '.'),
            'SNI_enabled' => true,
            'crypto_method' => self::cryptoMethod(),
        ]);
        $context = stream_context_create(['ssl' => $ssl]);
        // With 'tls' too, connect without encryption first: ssl:// would give the handshake its own deadline after that of
        // setting up the connection, together above the limit of the operation.
        $socket = stream_socket_client('tcp://' . $host . ':' . $this->config->port, $errno, $errstr,
            min(self::CONNECT_TIMEOUT, max(0.1, $this->remaining())), STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            throw $this->error(MailError::CONNECT, $errstr !== '' ? $errstr : $this->lastWarning());
        }
        $this->socket = $socket;
        if ($this->config->encryption === MailConfig::TLS) {
            $this->encrypt(self::CONNECT_TIMEOUT);
        }
        if ($this->config->encryption === MailConfig::STARTTLS && !$this->greetingArrives()) {
            $probe = $this->probeTls();
            if ($probe === 'tls') {
                throw $this->error(MailError::TLS, "The mail server sent no greeting but answers with TLS: this port expects 'tls' (usually port 465), not 'starttls'.");
            }
            if ($probe === 'plain') {
                // A service without a greeting that answers the handshake in clear text (such as a web server) also ends up
                // here: OpenSSL has already read the first bytes, the two cannot be told apart safely (R3). So the
                // message names the port as well.
                throw $this->error(MailError::SLOW, sprintf('The mail server answered too slowly: its greeting came after more than %s seconds. Or no mail server is running on this port; check the port.', self::seconds($this->greetingWait)));
            }
            if ($probe === 'slow') {
                throw $this->timedOut();
            }
            throw $this->error(MailError::CONNECT, 'The mail server did not answer in time.');
        }
        [$code, $text] = $this->readReply();
        if ($code !== 220) {
            throw $this->error(MailError::CONNECT, $text);
        }
        $this->greeted = true;
    }

    /** STARTTLS if needed; then EHLO. Returns the capabilities of the server after the encryption. */
    private function secure(): array
    {
        $caps = $this->ehlo();
        if ($this->config->encryption === MailConfig::TLS) {
            return $caps;
        }
        if (!in_array('STARTTLS', $caps, true)) {
            throw $this->error(MailError::TLS, 'The mail server does not offer STARTTLS on this port.');
        }
        $this->expect('STARTTLS', [220], MailError::TLS);
        $this->encrypt();
        return $this->ehlo();
    }

    /** Encrypts the connection, for at most $limit seconds; a failure becomes CERTIFICATE or TLS. */
    private function encrypt(float $limit = INF): void
    {
        $ok = $this->handshake($limit);
        if ($ok === true) {
            return;
        }
        if (($why = $this->certificateProblem()) !== null) {
            throw $this->error(MailError::CERTIFICATE, $why);
        }
        $why = $ok === null ? 'TLS handshake timed out.' : ($this->lastWarning() !== '' ? $this->lastWarning() : 'TLS handshake failed.');
        throw $this->error(MailError::TLS, $why);
    }

    /** Does the greeting arrive within GREETING_TIMEOUT (or half the remaining time)? Reads nothing yet. */
    private function greetingArrives(): bool
    {
        $this->greetingWait = max(0.0, min(self::GREETING_TIMEOUT, $this->remaining() / 2));
        return $this->awaitData($this->greetingWait);
    }

    /**
     * Waits at most $seconds until there is something to read (the end of the connection included); false: nothing came. An
     * interrupted wait counts as arrived, the caller then reads nothing and checks the time itself.
     */
    private function awaitData(float $seconds): bool
    {
        $read = [$this->socket];
        $write = $except = null;
        return stream_select($read, $write, $except, (int) floor($seconds), (int) (($seconds - floor($seconds)) * 1_000_000)) !== 0;
    }

    /**
     * Probe after a missing greeting with a TLS handshake.
     *
     * 'tls': it succeeds, the server speaks TLS from the start. A certificate that does not fit shows the same; then
     * fixing port and encryption comes first.
     * 'plain': the server has meanwhile sent something that is not TLS – usually its greeting, just too late.
     * OpenSSL reads only the header of a record from it (5 bytes) and reports "wrong version number"; the rest is
     * still on the connection. Both count as evidence, so that neither OpenSSL's wording nor a short greeting decides
     * on its own.
     * 'slow': something came, but until the time ran out too little to interpret it (a server that drips).
     * 'none': nothing within the time (or the connection is closed) – no answer.
     */
    private function probeTls(): string
    {
        $ok = $this->handshake();
        if ($ok === true || $this->certificateProblem() !== null) {
            return 'tls';
        }
        if ($ok === false && ($this->pendingBytes() || $this->notTlsProblem())) {
            return 'plain';
        }
        if ($ok === null && $this->heard) {
            return 'slow';
        }
        return 'none';
    }

    /** Are there unread bytes on the connection? Only looks (without reading and without waiting). */
    private function pendingBytes(): bool
    {
        stream_set_blocking($this->socket, false);
        try {
            return $this->peek();
        } finally {
            stream_set_blocking($this->socket, true);
        }
    }

    /** Like pendingBytes when the connection is already non-blocking. */
    private function peek(): bool
    {
        $peek = stream_socket_recvfrom($this->socket, 1, STREAM_PEEK);
        return is_string($peek) && $peek !== '';
    }

    /** Does OpenSSL report that the other side sent something other than TLS? */
    private function notTlsProblem(): bool
    {
        foreach ($this->warnings as $w) {
            if (preg_match('/wrong version number|unknown protocol|packet length too long|http request/i', $w) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * TLS handshake with the time limit of the operation, at most $limit seconds. Blocking, PHP would not keep to stream_set_timeout, but
     * to the deadline for setting up the connection; therefore non-blocking with stream_select.
     *
     * @return bool|null true succeeded, false failed, null time expired
     */
    private function handshake(float $limit = INF): ?bool
    {
        $until = min($this->deadline, microtime(true) + $limit);
        // Anything extra the server sent before the encryption must not count as its answer afterwards: it may come from
        // someone on the line.
        $this->buffer = '';
        stream_set_blocking($this->socket, false);
        try {
            while (true) {
                $ok = stream_socket_enable_crypto($this->socket, true, self::cryptoMethod());
                if ($ok !== 0) {
                    $this->heard = $this->heard || $ok === true;
                    return $ok === true;
                }
                $left = $until - microtime(true);
                if ($left <= 0) {
                    return null;
                }
                $this->awaitData($left);
                // Look before OpenSSL reads it: afterwards it can no longer be seen that something came.
                $this->heard = $this->heard || $this->peek();
            }
        } finally {
            stream_set_blocking($this->socket, true);
        }
    }

    /** @param list<string> $caps */
    private function login(array $caps): void
    {
        $mechanisms = [];
        foreach ($caps as $cap) {
            if (preg_match('/^AUTH[ =](.*)$/', $cap, $m) === 1) {
                $mechanisms = array_merge($mechanisms, preg_split('/\s+/', trim($m[1])) ?: []);
            }
        }
        $user = $this->config->username;
        $password = $this->config->password;
        if (in_array('PLAIN', $mechanisms, true)) {
            $this->expect('AUTH PLAIN ' . base64_encode("\0" . $user . "\0" . $password), [235], MailError::AUTH);
            return;
        }
        if (in_array('LOGIN', $mechanisms, true)) {
            $this->expect('AUTH LOGIN', [334], MailError::AUTH);
            $this->expect(base64_encode($user), [334], MailError::AUTH);
            $this->expect(base64_encode($password), [235], MailError::AUTH);
            return;
        }
        throw $this->error(MailError::AUTH, 'The mail server offers no login with PLAIN or LOGIN on this connection.');
    }

    /** @return list<string> capabilities in upper case, without the first line (greeting) */
    private function ehlo(): array
    {
        $text = $this->expect('EHLO ' . $this->heloName(), [250], MailError::OTHER);
        $lines = explode("\n", $text);
        return array_map(static fn(string $l): string => strtoupper(trim($l)), array_slice($lines, 1));
    }

    private function quit(): void
    {
        // The answer to QUIT does not matter: the work is done.
        try {
            $this->write("QUIT\r\n");
            $this->readReply();
        } catch (MailError) {
        }
    }

    /**
     * Sends a command and expects one of the codes; otherwise MailError $kind with the response.
     *
     * @param list<int> $codes
     * @return string text of the response (lines without code, joined with \n)
     */
    private function expect(string $command, array $codes, string $kind): string
    {
        $this->write($command . "\r\n");
        return $this->reply($codes, $kind);
    }

    /** @param list<int> $codes */
    private function reply(array $codes, string $kind): string
    {
        [$code, $text] = $this->readReply();
        if (!in_array($code, $codes, true)) {
            // 421: the server closes the connection (overloaded, time limit) – not an error of the settings.
            throw $this->error($code === 421 ? MailError::CONNECT : $kind, $code . ' ' . $text);
        }
        return $text;
    }

    /** @return array{int, string} code and text (multiline with \n) */
    private function readReply(): array
    {
        $lines = [];
        $code = 0;
        do {
            $line = $this->readLine();
            if (preg_match('/^([0-9]{3})([ -]?)(.*)$/', $line, $m) !== 1) {
                throw $this->error($this->greeted ? MailError::OTHER : MailError::CONNECT, 'Unexpected answer: ' . $line);
            }
            $code = (int) $m[1];
            $lines[] = $m[3];
            if (count($lines) > self::MAX_REPLY_LINES) {
                throw $this->error(MailError::OTHER, 'The mail server sent too many lines.');
            }
        } while ($m[2] === '-');
        return [$code, implode("\n", $lines)];
    }

    /**
     * The next line without its line ending. Non-blocking with stream_select: a deadline with stream_set_timeout would apply
     * anew to every read attempt, and a server that sends one character every second would hold up the operation indefinitely.
     */
    private function readLine(): string
    {
        stream_set_blocking($this->socket, false);
        try {
            while (($end = strpos($this->buffer, "\n")) === false) {
                if (strlen($this->buffer) >= self::MAX_LINE) {
                    throw $this->error($this->greeted ? MailError::OTHER : MailError::CONNECT, 'Unexpected answer: ' . $this->buffer);
                }
                $left = $this->remaining();
                if ($left <= 0) {
                    throw $this->timedOut();
                }
                // Read first, then wait: with TLS, decrypted data that stream_select knows nothing about may already be available.
                $chunk = fread($this->socket, 8192);
                if (is_string($chunk) && $chunk !== '') {
                    $this->buffer .= $chunk;
                    $this->heard = true;
                } elseif (stream_get_meta_data($this->socket)['eof']) {
                    throw $this->error($this->greeted ? MailError::OTHER : MailError::CONNECT, 'The mail server closed the connection.');
                } else {
                    $this->awaitData($left);
                }
            }
        } finally {
            stream_set_blocking($this->socket, true);
        }
        $line = substr($this->buffer, 0, $end);
        $this->buffer = substr($this->buffer, $end + 1);
        return rtrim($line, "\r");
    }

    /** Blocking with a deadline per write attempt: a message fits into the send buffer, a second attempt is rare. */
    private function write(string $data): void
    {
        while ($data !== '') {
            $this->setTimeout();
            $written = fwrite($this->socket, $data);
            if ($written === false || $written === 0) {
                if ($this->remaining() <= 0) {
                    throw $this->timedOut();
                }
                throw $this->error($this->greeted ? MailError::OTHER : MailError::CONNECT, 'The connection to the mail server broke off.');
            }
            $data = substr($data, $written);
        }
    }

    private function setTimeout(): void
    {
        $left = $this->remaining();
        if ($left <= 0) {
            throw $this->timedOut();
        }
        stream_set_timeout($this->socket, (int) floor($left), (int) (($left - floor($left)) * 1_000_000));
    }

    private function remaining(): float
    {
        return $this->deadline - microtime(true);
    }

    /** The time of the operation is up: SLOW if something had already come from the server, otherwise CONNECT. */
    private function timedOut(): MailError
    {
        return $this->heard
            ? $this->error(MailError::SLOW, sprintf('The mail server answered too slowly: it was not done after %s seconds.', self::seconds($this->timeout)))
            : $this->error(MailError::CONNECT, 'The mail server did not answer in time.');
    }

    private function error(string $kind, string $detail): MailError
    {
        return new MailError($kind, $this->config->redact($detail));
    }

    /** The warning that points to an invalid certificate; null if there is none. */
    private function certificateProblem(): ?string
    {
        foreach ($this->warnings as $w) {
            if (preg_match('/certificate verify failed|did not match expected|peer certificate|self[- ]signed|unable to get local issuer|certificate has expired/i', $w) === 1) {
                return $w;
            }
        }
        return null;
    }

    private function lastWarning(): string
    {
        $last = end($this->warnings);
        return $last === false ? '' : $last;
    }

    /** Name for EHLO: the domain of the sender address (a real, resolvable name; some reject "localhost"). */
    private function heloName(): string
    {
        return substr($this->config->from, strrpos($this->config->from, '@') + 1);
    }

    /** Seconds for a message: whole number, otherwise one digit after the decimal point ("2", "1.5"). */
    private static function seconds(float $s): string
    {
        $rounded = round($s, 1);
        return $rounded == floor($rounded) ? (string) (int) $rounded : number_format($rounded, 1, '.', '');
    }

    /** Only TLS 1.2 and 1.3. */
    private static function cryptoMethod(): int
    {
        return STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
    }

    /** Lines that start with a dot get a second one (RFC 5321, 4.5.2). */
    private static function dotStuff(string $data): string
    {
        return (string) preg_replace('/^\./m', '..', $data);
    }
}
