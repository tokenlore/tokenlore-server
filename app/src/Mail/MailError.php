<?php

declare(strict_types=1);

namespace Tokenlore\Mail;

// A send or a check at the mail server failed. kind says why (the website and the setup
// translate it into everyday language); detail is the mail server's response or a short English explanation,
// without credentials (MailConfig::redact) and without control characters.
final class MailError extends \RuntimeException
{
    /** No connection: server unreachable, wrong port, no response in time. */
    public const CONNECT = 'connect';
    /**
     * The mail server responds, but too slowly: only after the deadline for the greeting (with 'starttls'), or the
     * time limit of the operation ran out after something had already come from it. With no response at all it stays CONNECT. A different service on the port that
     * stays silent until the TLS handshake and then answers it in plain text (such as a web server) looks the same; the
     * texts therefore name the port as well.
     */
    public const SLOW = 'slow';
    /** Encryption was not established (STARTTLS missing, wrong kind for the port), without a certificate error. */
    public const TLS = 'tls';
    /** The mail server's certificate is invalid or is issued for a different name. */
    public const CERTIFICATE = 'certificate';
    /** Sign-in rejected (wrong user or password, no sign-in offered). */
    public const AUTH = 'auth';
    /** Sender address rejected (MAIL FROM). */
    public const SENDER = 'sender';
    /** Recipient address rejected (RCPT TO). */
    public const RECIPIENT = 'recipient';
    /** Anything else; detail names the mail server's response. */
    public const OTHER = 'other';
    /** The PHP function mail() does not exist on this server (disabled). */
    public const UNAVAILABLE = 'unavailable';
    /** mail() reports an error. */
    public const FAILED = 'failed';

    public const KINDS = [
        self::CONNECT, self::SLOW, self::TLS, self::CERTIFICATE, self::AUTH, self::SENDER, self::RECIPIENT,
        self::OTHER, self::UNAVAILABLE, self::FAILED,
    ];

    /** The maximum length detail may have (stored and shown). */
    private const MAX_DETAIL = 300;

    public readonly string $detail;

    public function __construct(public readonly string $kind, string $detail = '')
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new \LogicException('Unknown mail error kind: ' . $kind);
        }
        $this->detail = self::clean($detail);
        parent::__construct($kind . ($this->detail === '' ? '' : ': ' . $this->detail));
    }

    /** Without control characters (lines joined with " / "), valid UTF-8, at most MAX_DETAIL characters. */
    public static function clean(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $text = (string) preg_replace('/\s*[\r\n]+\s*/u', ' / ', trim($text));
        $text = (string) preg_replace('/[\p{Cc}\p{Cf}]/u', '', $text);
        return mb_strlen($text, 'UTF-8') > self::MAX_DETAIL ? mb_substr($text, 0, self::MAX_DETAIL - 1, 'UTF-8') . '…' : $text;
    }
}
