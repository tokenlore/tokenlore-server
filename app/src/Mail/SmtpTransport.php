<?php

declare(strict_types=1);

namespace Tokenlore\Mail;

// Versand über SMTP mit eigenem kleinen Client (kein Composer, keine fremde Bibliothek): Verbindung mit
// stream_socket_client, Verschlüsselung immer (STARTTLS, meist Port 587, oder TLS von Anfang an, meist 465), das
// Zertifikat wird gegen die Zertifikate des Systems und den Namen des Servers geprüft, Anmeldung mit AUTH PLAIN oder
// LOGIN. Eine Zeitgrenze gilt für den ganzen Vorgang, deutlich unter max_execution_time (30 s); jeder Fehler wird zu
// einem MailError mit Art und der Antwort des Mailservers ohne Zugangsdaten.
//
// Warnungen von PHP (Verbindung, TLS) fängt ein eigener Fehlerbehandler für die Dauer des Vorgangs ab: Sie verraten,
// ob es am Zertifikat lag, und dürfen nicht als Ausnahme ohne Art beim Aufrufer landen.
final class SmtpTransport implements Transport
{
    /** Standard für den ganzen Vorgang in Sekunden. */
    public const TIMEOUT = 20.0;
    /** Höchstens so lange für den Verbindungsaufbau. */
    private const CONNECT_TIMEOUT = 10.0;
    /**
     * Höchstens so lange (und höchstens die Hälfte der verbleibenden Zeit) auf die Begrüßung bei 'starttls'. Bleibt sie
     * aus, wartet der Server meist auf einen TLS-Handschlag (Port 465 mit 'starttls'); die andere Hälfte bleibt für die
     * Probe, ob er TLS spricht. Übliche Server grüßen in Millisekunden, manche nach einer Pause von wenigen Sekunden.
     */
    private const GREETING_TIMEOUT = 8.0;
    /** Schutz gegen einen Server, der endlos Zeilen schickt. */
    private const MAX_REPLY_LINES = 100;

    /** @var resource|null */
    private $socket = null;
    private float $deadline = 0.0;
    /** @var list<string> Warnungen von PHP während des Vorgangs */
    private array $warnings = [];
    /** Hat der Server schon geantwortet? Davor zählt jedes Scheitern als „keine Verbindung“. */
    private bool $greeted = false;
    /** So lange hat greetingArrives zuletzt auf die Begrüßung gewartet (Sekunden), für die Meldung SLOW. */
    private float $greetingWait = 0.0;

    /**
     * @param float $timeout Sekunden für den ganzen Vorgang (Verbindung bis QUIT)
     * @param array<string,mixed> $tlsExtra zusätzliche ssl-Optionen, nur für Tests (cafile eines Test-Zertifikats);
     *        die Prüfung des Zertifikats und des Namens lässt sich damit nicht abschalten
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
            // Umschlag mit der Rücksendeadresse: Meldungen über nicht zustellbare Mails gehen dorthin, nicht an from.
            $this->expect('MAIL FROM:<' . $message->bounceTo . '>', [250], MailError::SENDER);
            $this->expect('RCPT TO:<' . $message->to . '>', [250, 251], MailError::RECIPIENT);
            $this->expect('DATA', [354], MailError::OTHER);
            $this->write(self::dotStuff($message->toString()) . ".\r\n");
            $this->reply([250], MailError::OTHER);
            $this->quit();
        });
    }

    /** Verbinden, verschlüsseln, anmelden, dann $then; die Verbindung wird in jedem Fall geschlossen. */
    private function run(\Closure $then): void
    {
        $this->deadline = microtime(true) + $this->timeout;
        $this->warnings = [];
        $this->greeted = false;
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
        // Pflichtwerte zuletzt: tlsExtra (Tests) kann sie nicht überschreiben.
        $ssl = array_replace($this->tlsExtra, [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'peer_name' => rtrim($peer, '.'),
            'SNI_enabled' => true,
            'crypto_method' => self::cryptoMethod(),
        ]);
        $context = stream_context_create(['ssl' => $ssl]);
        $scheme = $this->config->encryption === MailConfig::TLS ? 'ssl' : 'tcp';
        $socket = stream_socket_client($scheme . '://' . $host . ':' . $this->config->port, $errno, $errstr,
            min(self::CONNECT_TIMEOUT, max(0.1, $this->remaining())), STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            if (($why = $this->certificateProblem()) !== null) {
                throw $this->error(MailError::CERTIFICATE, $why);
            }
            if ($scheme === 'ssl' && $this->tlsProblem()) {
                throw $this->error(MailError::TLS, $this->lastWarning());
            }
            throw $this->error(MailError::CONNECT, $errstr !== '' ? $errstr : $this->lastWarning());
        }
        $this->socket = $socket;
        if ($this->config->encryption === MailConfig::STARTTLS && !$this->greetingArrives()) {
            $probe = $this->probeTls();
            if ($probe === 'tls') {
                throw $this->error(MailError::TLS, "The mail server sent no greeting but answers with TLS: this port expects 'tls' (usually port 465), not 'starttls'.");
            }
            if ($probe === 'plain') {
                // Auch ein Dienst ohne Begrüßung, der den Handschlag in Klartext beantwortet (etwa ein Webserver), landet
                // hier: OpenSSL hat die ersten Bytes schon gelesen, beides ist nicht sicher zu trennen (R3). Darum nennt
                // die Meldung auch den Port.
                throw $this->error(MailError::SLOW, sprintf('The mail server answered too slowly: its greeting came after more than %s seconds. Or no mail server is running on this port; check the port.', self::seconds($this->greetingWait)));
            }
            throw $this->error(MailError::CONNECT, 'The mail server did not answer in time.');
        }
        [$code, $text] = $this->readReply();
        if ($code !== 220) {
            throw $this->error(MailError::CONNECT, $text);
        }
        $this->greeted = true;
    }

    /** STARTTLS, falls nötig; danach EHLO. Gibt die Fähigkeiten des Servers nach der Verschlüsselung zurück. */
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
        $ok = $this->handshake();
        if ($ok !== true) {
            if (($why = $this->certificateProblem()) !== null) {
                throw $this->error(MailError::CERTIFICATE, $why);
            }
            $why = $ok === null ? 'TLS handshake timed out.' : ($this->lastWarning() !== '' ? $this->lastWarning() : 'TLS handshake failed.');
            throw $this->error(MailError::TLS, $why);
        }
        return $this->ehlo();
    }

    /** Kommt die Begrüßung innerhalb von GREETING_TIMEOUT (oder der halben Restzeit)? Liest noch nichts. */
    private function greetingArrives(): bool
    {
        $wait = $this->greetingWait = max(0.0, min(self::GREETING_TIMEOUT, $this->remaining() / 2));
        $read = [$this->socket];
        $write = $except = null;
        $ready = stream_select($read, $write, $except, (int) floor($wait), (int) (($wait - floor($wait)) * 1_000_000));
        // false (unterbrochen) zählt wie angekommen: readReply entscheidet dann mit der vollen Zeitgrenze.
        return $ready !== 0;
    }

    /**
     * Probe nach ausgebliebener Begrüßung mit einem TLS-Handschlag.
     *
     * 'tls': Er gelingt, der Server spricht TLS von Anfang an. Ein Zertifikat, das nicht passt, zeigt das ebenso; dann
     * gilt zuerst, Port und Verschlüsselung zu richten.
     * 'plain': Der Server hat inzwischen etwas geschickt, das kein TLS ist – meist seine Begrüßung, nur zu spät.
     * OpenSSL liest davon nur den Kopf eines Datensatzes (5 Byte) und meldet „wrong version number“; der Rest liegt
     * noch auf der Verbindung. Beides gilt als Beleg, damit weder der Wortlaut von OpenSSL noch eine kurze Begrüßung
     * allein entscheidet.
     * 'none': nichts in der Zeit (oder die Verbindung ist zu) – keine Antwort.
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
        return 'none';
    }

    /** Liegen ungelesene Bytes auf der Verbindung? Schaut nur nach (ohne zu lesen und ohne zu warten). */
    private function pendingBytes(): bool
    {
        stream_set_blocking($this->socket, false);
        try {
            $peek = stream_socket_recvfrom($this->socket, 1, STREAM_PEEK);
        } finally {
            stream_set_blocking($this->socket, true);
        }
        return is_string($peek) && $peek !== '';
    }

    /** Meldet OpenSSL, dass die Gegenseite etwas anderes als TLS geschickt hat? */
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
     * TLS-Handschlag mit der Zeitgrenze des Vorgangs. Blockierend hielte sich PHP nicht an stream_set_timeout, sondern
     * an die Frist des Verbindungsaufbaus; darum nicht blockierend mit stream_select.
     *
     * @return bool|null true gelungen, false gescheitert, null Zeit abgelaufen
     */
    private function handshake(): ?bool
    {
        stream_set_blocking($this->socket, false);
        try {
            while (true) {
                $ok = stream_socket_enable_crypto($this->socket, true, self::cryptoMethod());
                if ($ok !== 0) {
                    return $ok === true;
                }
                $left = $this->remaining();
                if ($left <= 0) {
                    return null;
                }
                $read = [$this->socket];
                $write = $except = null;
                stream_select($read, $write, $except, (int) floor($left), (int) (($left - floor($left)) * 1_000_000));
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

    /** @return list<string> Fähigkeiten in Großbuchstaben, ohne die erste Zeile (Begrüßung) */
    private function ehlo(): array
    {
        $text = $this->expect('EHLO ' . $this->heloName(), [250], MailError::OTHER);
        $lines = explode("\n", $text);
        return array_map(static fn(string $l): string => strtoupper(trim($l)), array_slice($lines, 1));
    }

    private function quit(): void
    {
        // Die Antwort auf QUIT ist egal: Die Arbeit ist getan.
        try {
            $this->write("QUIT\r\n");
            $this->readReply();
        } catch (MailError) {
        }
    }

    /**
     * Schickt einen Befehl und erwartet einen der Codes; sonst MailError $kind mit der Antwort.
     *
     * @param list<int> $codes
     * @return string Text der Antwort (Zeilen ohne Code, mit \n verbunden)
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
            // 421: Der Server schließt die Verbindung (überlastet, Zeitlimit) – kein Fehler der Angaben.
            throw $this->error($code === 421 ? MailError::CONNECT : $kind, $code . ' ' . $text);
        }
        return $text;
    }

    /** @return array{int, string} Code und Text (mehrzeilig mit \n) */
    private function readReply(): array
    {
        $lines = [];
        $code = 0;
        do {
            $this->setTimeout();
            $line = fgets($this->socket, 2048);
            if ($line === false) {
                $meta = stream_get_meta_data($this->socket);
                $why = $meta['timed_out'] ? 'The mail server did not answer in time.' : 'The mail server closed the connection.';
                throw $this->error($this->greeted ? MailError::OTHER : MailError::CONNECT, $why);
            }
            $line = rtrim($line, "\r\n");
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

    private function write(string $data): void
    {
        while ($data !== '') {
            $this->setTimeout();
            $written = fwrite($this->socket, $data);
            if ($written === false || $written === 0) {
                throw $this->error($this->greeted ? MailError::OTHER : MailError::CONNECT, 'The connection to the mail server broke off.');
            }
            $data = substr($data, $written);
        }
    }

    private function setTimeout(): void
    {
        $left = $this->remaining();
        if ($left <= 0) {
            throw $this->error($this->greeted ? MailError::OTHER : MailError::CONNECT, 'The mail server did not answer in time.');
        }
        stream_set_timeout($this->socket, (int) floor($left), (int) (($left - floor($left)) * 1_000_000));
    }

    private function remaining(): float
    {
        return $this->deadline - microtime(true);
    }

    private function error(string $kind, string $detail): MailError
    {
        return new MailError($kind, $this->config->redact($detail));
    }

    /** Die Warnung, die auf ein ungültiges Zertifikat zeigt; null, wenn keine. */
    private function certificateProblem(): ?string
    {
        foreach ($this->warnings as $w) {
            if (preg_match('/certificate verify failed|did not match expected|peer certificate|self[- ]signed|unable to get local issuer|certificate has expired/i', $w) === 1) {
                return $w;
            }
        }
        return null;
    }

    private function tlsProblem(): bool
    {
        foreach ($this->warnings as $w) {
            if (preg_match('/SSL|TLS|crypto/i', $w) === 1) {
                return true;
            }
        }
        return false;
    }

    private function lastWarning(): string
    {
        $last = end($this->warnings);
        return $last === false ? '' : $last;
    }

    /** Name für EHLO: die Domain der Absenderadresse (ein echter, auflösbarer Name; „localhost“ lehnen manche ab). */
    private function heloName(): string
    {
        return substr($this->config->from, strrpos($this->config->from, '@') + 1);
    }

    /** Sekunden für eine Meldung: ganze Zahl, sonst eine Stelle nach dem Komma („2“, „1.5“). */
    private static function seconds(float $s): string
    {
        $rounded = round($s, 1);
        return $rounded == floor($rounded) ? (string) (int) $rounded : number_format($rounded, 1, '.', '');
    }

    /** Nur TLS 1.2 und 1.3. */
    private static function cryptoMethod(): int
    {
        return STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
    }

    /** Zeilen, die mit einem Punkt beginnen, bekommen einen zweiten (RFC 5321, 4.5.2). */
    private static function dotStuff(string $data): string
    {
        return (string) preg_replace('/^\./m', '..', $data);
    }
}
