<?php

declare(strict_types=1);

namespace Tokenlore\Mail;

use InvalidArgumentException;

// A mail as plain text in UTF-8 (no HTML: robust, less often spam). Builds the headers itself (Date,
// Message-ID, From, To, Subject encoded per RFC 2047, MIME) and the text in Quoted-Printable with CRLF. Every value from
// input is checked first: a line break in address or subject would otherwise smuggle in its own headers
// (such as Bcc); create() rejects that instead of quietly truncating.
//
// from is the visible sender, bounceTo the return address for the envelope (SMTP MAIL FROM, -f with mail()); it
// appears in no header. A reply address (Reply-To) deliberately does not exist: whoever answers replies to from.
// Auto-Submitted and X-Auto-Response-Suppress keep out out-of-office notes and similar automatic replies
// (RFC 3834; the second line is the one Exchange looks at).
final class Message
{
    /** Display name in From; fixed, so no value from input ends up there. */
    public const FROM_NAME = 'tokenlore';
    private const MAX_SUBJECT = 200;
    private const MAX_ADDRESS = 254;
    // Bytes per encoded word: 45 bytes give 60 Base64 characters, with =?UTF-8?B?…?= under the 75 from RFC 2047.
    private const WORD_BYTES = 45;

    /** @param array<string,string> $headers */
    private function __construct(
        public readonly string $from,
        public readonly string $bounceTo,
        public readonly string $to,
        public readonly string $subject,
        public readonly string $text,
        private readonly array $headers,
    ) {
    }

    /**
     * @param int|null $now Unix seconds for Date (default: now)
     * @param string|null $bounceTo envelope return address (default: $from)
     * @throws InvalidArgumentException on an invalid address, control characters in the subject or invalid UTF-8
     */
    public static function create(string $from, string $to, string $subject, string $text, ?int $now = null, ?string $bounceTo = null): self
    {
        $bounceTo ??= $from;
        foreach (['from' => $from, 'bounce' => $bounceTo, 'to' => $to] as $name => $address) {
            if (!self::validAddress($address)) {
                throw new InvalidArgumentException('Invalid ' . $name . ' address.');
            }
        }
        if ($subject === '' || !mb_check_encoding($subject, 'UTF-8') || preg_match('/[\p{Cc}\p{Zl}\p{Zp}]/u', $subject) === 1
            || mb_strlen($subject, 'UTF-8') > self::MAX_SUBJECT) {
            throw new InvalidArgumentException('Invalid subject.');
        }
        if (!mb_check_encoding($text, 'UTF-8')) {
            throw new InvalidArgumentException('Text is not valid UTF-8.');
        }
        $domain = substr($from, strrpos($from, '@') + 1);
        $headers = [
            'Date' => date(DATE_RFC2822, $now ?? time()),
            'Message-ID' => '<' . bin2hex(random_bytes(16)) . '@' . $domain . '>',
            'From' => self::FROM_NAME . ' <' . $from . '>',
            'To' => $to,
            'Subject' => self::encodeHeader($subject),
            'MIME-Version' => '1.0',
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Transfer-Encoding' => 'quoted-printable',
            'Auto-Submitted' => 'auto-generated',
            'X-Auto-Response-Suppress' => 'All',
        ];
        return new self($from, $bounceTo, $to, $subject, $text, $headers);
    }

    /**
     * Valid address for header and SMTP: only ASCII, valid per filter_var (without space, control and bracket characters),
     * at most 254 characters. International addresses (SMTPUTF8) are not supported.
     */
    public static function validAddress(string $address): bool
    {
        return $address !== ''
            && strlen($address) <= self::MAX_ADDRESS
            && preg_match('/[\x00-\x20\x7f<>"(),;:\\\\\[\]]/', $address) === 0
            && filter_var($address, FILTER_VALIDATE_EMAIL) !== false;
    }

    /** @return array<string,string> the headers in their order, values already encoded */
    public function headers(): array
    {
        return $this->headers;
    }

    /** The text in Quoted-Printable, line endings CRLF. */
    public function encodedBody(): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $this->text);
        return quoted_printable_encode(str_replace("\n", "\r\n", $text));
    }

    /** The whole message for SMTP DATA (without dot doubling, the delivery path does that). */
    public function toString(): string
    {
        $lines = '';
        foreach ($this->headers as $name => $value) {
            $lines .= $name . ': ' . $value . "\r\n";
        }
        return $lines . "\r\n" . $this->encodedBody() . "\r\n";
    }

    /**
     * Header value per RFC 2047: pure ASCII stays, otherwise encoded words (Base64), separated by a line break
     * plus space, never split in the middle of a UTF-8 character.
     */
    public static function encodeHeader(string $value): string
    {
        if (preg_match('/^[\x20-\x7e]*\z/', $value) === 1 && !str_contains($value, '=?')) {
            return $value;
        }
        $words = [];
        $chunk = '';
        foreach (mb_str_split($value, 1, 'UTF-8') as $char) {
            if (strlen($chunk) + strlen($char) > self::WORD_BYTES) {
                $words[] = $chunk;
                $chunk = '';
            }
            $chunk .= $char;
        }
        if ($chunk !== '') {
            $words[] = $chunk;
        }
        return implode("\r\n ", array_map(static fn(string $w): string => '=?UTF-8?B?' . base64_encode($w) . '?=', $words));
    }
}
