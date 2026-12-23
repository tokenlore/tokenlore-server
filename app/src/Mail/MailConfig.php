<?php

declare(strict_types=1);

namespace Tokenlore\Mail;

// The checked values from mail.local.php (MailFile::load reads and checks them). With transport mail, host, port,
// encryption, username and password are empty or 0: mail() uses the hoster's sending.
//
// from is the visible sender (From header); it may be an address without a mailbox (such as tokenlore-noreply@…),
// then replies come back to the responder as errors. bounceTo is the return address in the envelope (MAIL FROM
// or -f): mail servers send messages about undeliverable mail there, so it must be a real mailbox.
final class MailConfig
{
    public const SMTP = 'smtp';
    public const PHP_MAIL = 'mail';

    public const STARTTLS = 'starttls';
    public const TLS = 'tls';

    // Check value of the settings (fingerprint): PBKDF2 instead of a simple hash, because the password is in it. Whoever
    // has captured the database should not be able to try out a weak SMTP password with a few machines. More
    // rounds cost every request that checks the state of mail sending (measured: 20 000 ≈ 4 ms). The salt is random
    // per check and stands in front of the value: precomputed tables do not help across several captured databases.
    // It is created without a database, since the setup checks before there is one.
    private const FINGERPRINT_CONTEXT = 'tokenlore-mail-settings:';
    private const FINGERPRINT_ROUNDS = 20000;
    /** From this length on, a value is removed in redact() even in the middle of a word. */
    private const REDACT_ANYWHERE = 8;

    public function __construct(
        public readonly string $transport,
        public readonly string $from,
        public readonly string $bounceTo,
        public readonly string $host = '',
        public readonly int $port = 0,
        public readonly string $encryption = '',
        public readonly string $username = '',
        #[\SensitiveParameter] public readonly string $password = '',
    ) {
    }

    /**
     * Check value of all settings including the password: "<salt, 32 hex characters>:<PBKDF2, 64 hex characters>". The server stores
     * it after a successful check; if a setting changes, it no longer matches (matchesFingerprint), and sending
     * counts as unchecked again.
     *
     * Without bounceTo: the check sends no MAIL FROM, so a new return address does not require a new check.
     * The other values go in the same form as before this field, otherwise no
     * stored check value would have matched after the update.
     *
     * @param string|null $salt 32 hex characters (lowercase); null: a new, random one
     * @throws \InvalidArgumentException on invalid salt
     */
    public function fingerprint(?string $salt = null): string
    {
        $salt ??= bin2hex(random_bytes(16));
        if (preg_match('/^[0-9a-f]{32}\z/', $salt) !== 1) {
            throw new \InvalidArgumentException('Invalid fingerprint salt.');
        }
        $canonical = json_encode([$this->transport, $this->from, $this->host, $this->port, $this->encryption, $this->username, $this->password],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $salt . ':' . hash_pbkdf2('sha256', $canonical, self::FINGERPRINT_CONTEXT . $salt, self::FINGERPRINT_ROUNDS);
    }

    /** Does a stored check value match these values? A value in a different form never matches. */
    public function matchesFingerprint(string $stored): bool
    {
        if (preg_match('/^([0-9a-f]{32}):[0-9a-f]{64}\z/', $stored, $m) !== 1) {
            return false;
        }
        return hash_equals($stored, $this->fingerprint($m[1]));
    }

    /**
     * What the admin may see (type, server, port, sender, return address): never user or password.
     *
     * @return array{transport:string, host:?string, port:?int, encryption:?string, from:string, bounce_to:string}
     */
    public function summary(): array
    {
        $smtp = $this->transport === self::SMTP;
        return [
            'transport' => $this->transport,
            'host' => $smtp ? $this->host : null,
            'port' => $smtp ? $this->port : null,
            'encryption' => $smtp ? $this->encryption : null,
            'from' => $this->from,
            'bounce_to' => $this->bounceTo,
        ];
    }

    /**
     * Removes credentials from a text (answer of the mail server, error message from PHP): user and password,
     * also Base64-encoded, as they went over the line during AUTH. Only the logged-in admin sees the messages;
     * server and addresses therefore stay. Values under REDACT_ANYWHERE characters only as a whole word. Limit: a
     * short password that the server quotes glued to a word stays.
     */
    public function redact(string $text): string
    {
        $secrets = [];
        foreach ([$this->password, $this->username] as $value) {
            if ($value !== '') {
                $secrets[] = $value;
                $secrets[] = base64_encode($value);
            }
        }
        if ($this->username !== '' || $this->password !== '') {
            $secrets[] = base64_encode("\0" . $this->username . "\0" . $this->password);
        }
        // Longest first, so that no part of a longer value is left.
        usort($secrets, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($secrets as $secret) {
            // Short values (such as the user "info") only as a whole word: otherwise they would chop up the answer
            // ("…rmation"). ASCII letters and digits decide the word boundary; without /u, so that broken UTF-8 does not prevent the removal.
            $text = strlen($secret) >= self::REDACT_ANYWHERE
                ? str_ireplace($secret, '…', $text)
                : (string) preg_replace('/(?<![A-Za-z0-9])' . preg_quote($secret, '/') . '(?![A-Za-z0-9])/i', '…', $text);
        }
        return $text;
    }
}
