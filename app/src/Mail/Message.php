<?php

declare(strict_types=1);

namespace Tokenlore\Mail;

use InvalidArgumentException;

// Eine Mail als reiner Text in UTF-8 (kein HTML: robust, landet seltener im Spam). Baut die Kopfzeilen selbst (Date,
// Message-ID, From, To, Subject kodiert nach RFC 2047, MIME) und den Text in Quoted-Printable mit CRLF. Jeder Wert aus
// einer Eingabe wird vorher geprüft: Ein Zeilenumbruch in Adresse oder Betreff würde sonst eigene Kopfzeilen
// einschleusen (etwa Bcc); create() lehnt das ab, statt still zu kürzen.
//
// from ist der sichtbare Absender, bounceTo die Rücksendeadresse für den Umschlag (SMTP MAIL FROM, -f bei mail()); sie
// steht in keiner Kopfzeile. Eine Antwortadresse (Reply-To) gibt es absichtlich nicht: Wer antwortet, antwortet an from.
// Auto-Submitted und X-Auto-Response-Suppress halten Abwesenheitsnotizen und ähnliche automatische Antworten ab
// (RFC 3834; die zweite Zeile beachtet Exchange).
final class Message
{
    /** Anzeigename im From; fest, damit kein Wert aus einer Eingabe dort landet. */
    public const FROM_NAME = 'tokenlore';
    private const MAX_SUBJECT = 200;
    private const MAX_ADDRESS = 254;
    // Bytes je kodiertem Wort: 45 Bytes ergeben 60 Zeichen Base64, mit =?UTF-8?B?…?= unter den 75 aus RFC 2047.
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
     * @param int|null $now Unix-Sekunden für Date (Standard: jetzt)
     * @param string|null $bounceTo Rücksendeadresse des Umschlags (Standard: $from)
     * @throws InvalidArgumentException bei ungültiger Adresse, Steuerzeichen im Betreff oder ungültigem UTF-8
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
     * Gültige Adresse für Kopfzeile und SMTP: nur ASCII nach filter_var (ohne Leer-, Steuer- und Klammerzeichen),
     * höchstens 254 Zeichen. Internationale Adressen (SMTPUTF8) werden nicht unterstützt.
     */
    public static function validAddress(string $address): bool
    {
        return $address !== ''
            && strlen($address) <= self::MAX_ADDRESS
            && preg_match('/[\x00-\x20\x7f<>"(),;:\\\\\[\]]/', $address) === 0
            && filter_var($address, FILTER_VALIDATE_EMAIL) !== false;
    }

    /** @return array<string,string> die Kopfzeilen in ihrer Reihenfolge, Werte schon kodiert */
    public function headers(): array
    {
        return $this->headers;
    }

    /** Der Text in Quoted-Printable, Zeilenenden CRLF. */
    public function encodedBody(): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $this->text);
        return quoted_printable_encode(str_replace("\n", "\r\n", $text));
    }

    /** Die ganze Nachricht für SMTP DATA (ohne Punkt-Verdopplung, die macht der Versandweg). */
    public function toString(): string
    {
        $lines = '';
        foreach ($this->headers as $name => $value) {
            $lines .= $name . ': ' . $value . "\r\n";
        }
        return $lines . "\r\n" . $this->encodedBody() . "\r\n";
    }

    /**
     * Kopfzeilenwert nach RFC 2047: reines ASCII bleibt, sonst kodierte Wörter (Base64), getrennt durch Zeilenumbruch
     * plus Leerzeichen, nie mitten in einem UTF-8-Zeichen geteilt.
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
