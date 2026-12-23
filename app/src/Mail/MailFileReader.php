<?php

declare(strict_types=1);

namespace Tokenlore\Mail;

// Liest den Inhalt von mail.local.php, ohne ihn auszuführen: `<?php`, dann `return` mit einer Liste fester Werte (Text
// in '…' oder "…", Zahlen, true, false, null, Listen darin). Ausführen (require) geht nicht, weil PHP manche Fehler
// (doppeltes Komma, exit) nicht fangen lässt; dann bräche jede Anfrage mit Sitzung ab. Die Erweiterung tokenizer
// verlangt tokenlore nicht, und sie erkennt das doppelte Komma auch nicht.
//
// Regel: Was hier gilt, hat genau den Wert, den PHP beim Ausführen liefert (MailFileReaderTest vergleicht mit require).
// Alles andere wird zu einem MailConfigError mit Zeile, der nie ein Stück der Datei nennt. Der ganze Leser geht
// einmal vorwärts durch den Text und nutzt dafür strspn/strcspn statt längerer regulärer Ausdrücke, die an großen
// Dateien an den Grenzen von PCRE scheitern.
final class MailFileReader
{
    private const BOM = "\xEF\xBB\xBF";
    private const SPACE = " \t\r\n";
    /** Tiefer verschachtelte Listen gelten nicht: Kein Feld braucht eine, und der Leser ruft sich je Ebene selbst auf. */
    private const MAX_DEPTH = 8;

    private int $pos = 0;
    private readonly int $length;
    /** Beginn des ersten Texts, der über das Zeilenende hinausgeht: dort fehlt fast immer das schließende Zeichen. */
    private ?int $openText = null;
    /** @var array<int|string,int> Stelle des Werts je Feld der äußeren Liste */
    private array $offsets = [];

    public function __construct(#[\SensitiveParameter] private readonly string $source)
    {
        $this->length = strlen($source);
    }

    /**
     * Der Wert hinter `return`, wie require ihn lieferte.
     *
     * @throws MailConfigError
     */
    public function read(): mixed
    {
        $this->openTag();
        $this->skip();
        if ($this->word() === 'declare') {
            $this->declareStatement();
        }
        $this->skip();
        while ($this->char() === ';') {
            $this->pos++;
            $this->skip();
        }
        if ($this->atClosingTag()) {
            throw $this->error(MailConfigError::SYNTAX);
        }
        if ($this->word() !== 'return') {
            // Eigener Code nur, wenn auch eine Liste zurückkommt; sonst hilft der Hinweis auf das fehlende return mehr.
            throw preg_match('/\breturn\s*(?:\[|array\b)/i', substr($this->source, $this->pos)) === 1
                ? $this->error(MailConfigError::BROKEN)
                : new MailConfigError(MailConfigError::NOT_ARRAY);
        }
        $this->pos += strlen('return');
        $this->skip();
        $value = $this->char() === ';' || $this->atClosingTag() ? null : $this->value(0);
        $this->end();
        return $value;
    }

    /** Zeile, in der der Wert eines Felds beginnt; null, wenn es das Feld nicht gibt. Erst nach read(). */
    public function lineOf(string $field): ?int
    {
        return isset($this->offsets[$field]) ? $this->line($this->offsets[$field]) : null;
    }

    private function openTag(): void
    {
        // UTF-16 („Unicode“ im Windows-Editor): Der Rat zu UTF-8 hilft, der zum fehlenden <?php nicht.
        if (str_starts_with($this->source, "\xFF\xFE") || str_starts_with($this->source, "\xFE\xFF")) {
            throw new MailConfigError(MailConfigError::ENCODING, null, 1);
        }
        if (str_starts_with($this->source, self::BOM)) {
            $this->pos = strlen(self::BOM);
        }
        if (preg_match('/\G<\?php(?=[ \t\r\n]|\z)/i', $this->source, $m, 0, $this->pos) !== 1) {
            throw new MailConfigError(MailConfigError::OUTPUT);
        }
        $this->pos += strlen($m[0]);
    }

    /** `declare(strict_types=1);` steht in vielen Vorlagen für PHP-Dateien und ändert an festen Werten nichts. */
    private function declareStatement(): void
    {
        $this->pos += strlen('declare');
        $this->expect('(');
        $this->skip();
        if ($this->word() !== 'strict_types') {
            throw $this->error(MailConfigError::BROKEN);
        }
        $this->pos += strlen('strict_types');
        $this->expect('=');
        $this->skip();
        if ($this->char() !== '0' && $this->char() !== '1') {
            throw $this->error(MailConfigError::SYNTAX);
        }
        $this->pos++;
        $this->expect(')');
        $this->expect(';');
    }

    /** Nach dem Wert: `;` oder das schließende PHP-Tag. Text dahinter gäbe PHP nach return nicht mehr aus. */
    private function end(): void
    {
        $this->skip();
        if (!$this->atClosingTag()) {
            $this->expectAfterValue(';');
        }
        $this->skip();
        while ($this->char() === ';') {
            $this->pos++;
            $this->skip();
        }
        if ($this->pos < $this->length && !$this->atClosingTag()) {
            throw $this->error(MailConfigError::BROKEN);
        }
    }

    private function value(int $depth): mixed
    {
        $c = $this->char();
        if ($c === "'") {
            return $this->singleQuoted();
        }
        if ($c === '"') {
            return $this->doubleQuoted();
        }
        if ($c === '[') {
            $this->pos++;
            return $this->items(']', $depth);
        }
        if ($c === '-' || $c === '+' || ($c !== '' && strspn($c, '0123456789.') === 1)) {
            return $this->number();
        }
        $word = $this->word();
        if ($word === 'array') {
            $start = $this->pos;
            $this->pos += strlen($word);
            $this->skip();
            if ($this->char() === '(') {
                $this->pos++;
                return $this->items(')', $depth);
            }
            $this->pos = $start;
        } elseif ($word === 'true' || $word === 'false' || $word === 'null') {
            $this->pos += strlen($word);
            return $word === 'null' ? null : $word === 'true';
        }
        // Ein Satzzeichen, wo ein Wert stehen muss, ist ein Schreibfehler (doppeltes Komma, fehlender Wert); alles
        // andere ist kein fester Wert (Funktion, Variable, Text ohne Anführungszeichen).
        throw $this->error($c === '' || strspn($c, ',;)]=') === 1 || $this->atClosingTag() ? MailConfigError::SYNTAX : MailConfigError::BROKEN);
    }

    /** @return array<mixed> der Inhalt einer Liste bis zu ihrer schließenden Klammer $close */
    private function items(string $close, int $depth): array
    {
        if ($depth >= self::MAX_DEPTH) {
            throw $this->error(MailConfigError::BROKEN);
        }
        $out = [];
        while (true) {
            $this->skip();
            if ($this->char() === $close) {
                $this->pos++;
                return $out;
            }
            $start = $this->pos;
            $value = $this->value($depth + 1);
            $this->skip();
            if (substr($this->source, $this->pos, 2) === '=>') {
                if (!is_string($value) && !is_int($value)) {
                    throw $this->error(MailConfigError::BROKEN, $start);
                }
                $key = $value;
                $this->pos += 2;
                $this->skip();
                $start = $this->pos;
                $value = $this->value($depth + 1);
                $this->skip();
                $out[$key] = $value;
                if ($depth === 0) {
                    $this->offsets[$key] = $start;
                }
            } elseif (array_key_exists(PHP_INT_MAX, $out)) {
                // Danach gibt es keine freie Nummer mehr; PHP bräche hier mit einem Fehler ab.
                throw $this->error(MailConfigError::BROKEN, $start);
            } else {
                $out[] = $value;
            }
            if ($this->char() !== $close) {
                $this->expectAfterValue(',');
            }
        }
    }

    private function singleQuoted(): string
    {
        $start = $this->pos++;
        $out = '';
        while (true) {
            $n = strcspn($this->source, "'\\", $this->pos);
            $out .= substr($this->source, $this->pos, $n);
            $this->pos += $n;
            $c = $this->char();
            if ($c === '') {
                throw $this->error(MailConfigError::SYNTAX, $start);
            }
            $this->pos++;
            if ($c === "'") {
                $this->noteOpenText($start);
                return $out;
            }
            // Nur \' und \\ sind besonders; vor jedem anderen Zeichen bleibt der \ stehen.
            $next = $this->char();
            if ($next === "'" || $next === '\\') {
                $out .= $next;
                $this->pos++;
            } else {
                $out .= '\\';
            }
        }
    }

    private function doubleQuoted(): string
    {
        $start = $this->pos++;
        $out = '';
        while (true) {
            $n = strcspn($this->source, '"\\${', $this->pos);
            $out .= substr($this->source, $this->pos, $n);
            $this->pos += $n;
            $c = $this->char();
            if ($c === '') {
                throw $this->error(MailConfigError::SYNTAX, $start);
            }
            if ($c === '"') {
                $this->pos++;
                $this->noteOpenText($start);
                return $out;
            }
            if ($c === '\\') {
                $out .= $this->escape();
                continue;
            }
            // Eine Variable steht in „$name“, „${…“ und „{$…“; ein $ oder { vor etwas anderem ist nur ein Zeichen.
            if (preg_match('/\G(?:\$[A-Za-z_\x80-\xff{]|\{\$)/', $this->source, $m, 0, $this->pos) === 1) {
                throw $this->error(MailConfigError::BROKEN);
            }
            $out .= $c;
            $this->pos++;
        }
    }

    /** Ein \ in "…" mit dem, was dazugehört, nach den Regeln von PHP. */
    private function escape(): string
    {
        $next = substr($this->source, $this->pos + 1, 1);
        $plain = ['n' => "\n", 't' => "\t", 'r' => "\r", 'v' => "\v", 'e' => "\e", 'f' => "\f", '\\' => '\\', '$' => '$', '"' => '"'];
        if (isset($plain[$next])) {
            $this->pos += 2;
            return $plain[$next];
        }
        if (preg_match('/\G\\\\([0-7]{1,3})/', $this->source, $m, 0, $this->pos) === 1) {
            $this->pos += strlen($m[0]);
            return chr(((int) octdec($m[1])) & 0xFF);
        }
        if (preg_match('/\G\\\\[xX]([0-9A-Fa-f]{1,2})/', $this->source, $m, 0, $this->pos) === 1) {
            $this->pos += strlen($m[0]);
            return chr((int) hexdec($m[1]));
        }
        if (substr($this->source, $this->pos + 1, 2) === 'u{') {
            if (preg_match('/\G\\\\u\{0*+([0-9A-Fa-f]{0,6})\}/', $this->source, $m, 0, $this->pos) !== 1
                || $m[0] === '\\u{}' || hexdec($m[1]) > 0x10FFFF) {
                throw $this->error(MailConfigError::SYNTAX);
            }
            $this->pos += strlen($m[0]);
            return self::utf8((int) hexdec($m[1]));
        }
        $this->pos++;
        return '\\';
    }

    /** Wie PHP bei \u{…}: auch für die Hälften von Ersatzpaaren, die mb_chr ablehnt. */
    private static function utf8(int $code): string
    {
        return match (true) {
            $code < 0x80 => chr($code),
            $code < 0x800 => chr(0xC0 | $code >> 6) . chr(0x80 | $code & 0x3F),
            $code < 0x10000 => chr(0xE0 | $code >> 12) . chr(0x80 | $code >> 6 & 0x3F) . chr(0x80 | $code & 0x3F),
            default => chr(0xF0 | $code >> 18) . chr(0x80 | $code >> 12 & 0x3F) . chr(0x80 | $code >> 6 & 0x3F) . chr(0x80 | $code & 0x3F),
        };
    }

    private function number(): int|float
    {
        $start = $this->pos;
        $sign = 1;
        if ($this->char() === '-' || $this->char() === '+') {
            $sign = $this->char() === '-' ? -1 : 1;
            $this->pos++;
            $this->skip();
        }
        // Auch ein Vorzeichen vor etwas anderem (Funktion, Text) landet hier und ist kein fester Wert.
        if (preg_match('/\G(?:[0-9.][0-9A-Za-z_.]*+(?:(?<=[eE])[+-][0-9_]++)?)/', $this->source, $m, 0, $this->pos) !== 1) {
            throw $this->error(MailConfigError::BROKEN, $start);
        }
        $this->pos += strlen($m[0]);
        $digits = '[0-9]+(?:_[0-9]+)*';
        $text = str_replace('_', '', $m[0]);
        $number = match (true) {
            preg_match('/^(?:0|[1-9][0-9]*(?:_[0-9]+)*)\z/', $m[0]) === 1 => $text + 0,
            preg_match('/^0[xX][0-9A-Fa-f]+(?:_[0-9A-Fa-f]+)*\z/', $m[0]) === 1 => hexdec(substr($text, 2)),
            preg_match('/^0[bB][01]+(?:_[01]+)*\z/', $m[0]) === 1 => bindec(substr($text, 2)),
            preg_match('/^0(?:[oO]|_)?[0-7]+(?:_[0-7]+)*\z/', $m[0]) === 1 => octdec(ltrim($text, 'oO0') ?: '0'),
            preg_match("/^(?:(?:$digits)?\\.$digits|$digits\\.?)(?:[eE][+-]?$digits)?\\z/", $m[0]) === 1
                && preg_match('/[.eE]/', $m[0]) === 1 => (float) $text,
            default => throw $this->error(MailConfigError::SYNTAX, $start),
        };
        return $sign * $number;
    }

    /** Überspringt Leerraum und Kommentare; Kommentare dürfen beliebige Bytes enthalten. */
    private function skip(): void
    {
        while (true) {
            $this->pos += strspn($this->source, self::SPACE, $this->pos);
            $two = substr($this->source, $this->pos, 2);
            if ($two === '/*') {
                $end = strpos($this->source, '*/', $this->pos + 2);
                if ($end === false) {
                    throw $this->error(MailConfigError::SYNTAX);
                }
                $this->pos = $end + 2;
            } elseif ($two === '//' || ($two !== '#[' && str_starts_with($two, '#'))) {
                // Bis zum Zeilenende oder bis zum schließenden PHP-Tag: Es gilt auch in einem Kommentar.
                $line = strcspn($this->source, "\r\n", $this->pos);
                $tag = strpos(substr($this->source, $this->pos, $line), '?>');
                $this->pos += $tag === false ? $line : $tag;
            } else {
                return;
            }
        }
    }

    /** Das Wort an dieser Stelle in Kleinbuchstaben (PHP unterscheidet bei return, array, true … nicht); sonst ''. */
    private function word(): string
    {
        return preg_match('/\G[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*+/', $this->source, $m, 0, $this->pos) === 1 ? strtolower($m[0]) : '';
    }

    private function char(): string
    {
        return substr($this->source, $this->pos, 1);
    }

    private function atClosingTag(): bool
    {
        return substr($this->source, $this->pos, 2) === '?>';
    }

    private function expect(string $char): void
    {
        $this->skip();
        if ($this->char() !== $char) {
            throw $this->error(MailConfigError::SYNTAX);
        }
        $this->pos++;
    }

    /** Wie expect; ein Punkt hinter einem Wert setzt Texte zusammen und ist damit kein fester Wert. */
    private function expectAfterValue(string $char): void
    {
        if ($this->char() === '.') {
            throw $this->error(MailConfigError::BROKEN);
        }
        $this->expect($char);
    }

    private function noteOpenText(int $start): void
    {
        if ($this->openText === null && strcspn($this->source, "\r\n", $start, $this->pos - $start) < $this->pos - $start) {
            $this->openText = $start;
        }
    }

    /**
     * Fehler an der Stelle $offset (sonst hier). Ging vorher ein Text über das Zeilenende hinaus, nennt er dessen
     * Beginn: Bei 'ab\' oder einem vergessenen ' stolpert der Leser erst eine Zeile später.
     */
    private function error(string $reason, ?int $offset = null): MailConfigError
    {
        return new MailConfigError($reason, null, $this->line($this->openText ?? $offset ?? $this->pos));
    }

    private function line(int $offset): int
    {
        // Am Ende der Datei die letzte Zeile mit Inhalt, nicht die leere dahinter.
        $before = $offset >= $this->length ? rtrim($this->source, self::SPACE) : substr($this->source, 0, $offset);
        return 1 + (int) preg_match_all('/\r\n|\r|\n/', $before);
    }
}
