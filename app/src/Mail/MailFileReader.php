<?php

declare(strict_types=1);

namespace Tokenlore\Mail;

// Reads the content of mail.local.php without executing it: `<?php`, then `return` with a list of fixed values (text
// in '…' or "…", numbers, true, false, null, lists inside it). Executing (require) is not an option because PHP does not
// let some errors (double comma, exit) be caught; every request with a session would then abort. tokenlore does not
// require the extension tokenizer, and it does not detect the double comma either.
//
// Rule: what is valid here has exactly the value PHP returns when executing it (MailFileReaderTest compares with require).
// Everything else becomes a MailConfigError with a line, which never names a piece of the file. The whole reader goes
// forward through the text once and uses strspn/strcspn for it instead of longer regular expressions, which on large
// files fail at the limits of PCRE.
final class MailFileReader
{
    private const BOM = "\xEF\xBB\xBF";
    private const SPACE = " \t\r\n";
    /** Lists nested more deeply are not valid: no field needs one, and the reader calls itself for each level. */
    private const MAX_DEPTH = 8;

    private int $pos = 0;
    private readonly int $length;
    /** Start of the first text that goes past the end of the line: there the closing character is almost always missing. */
    private ?int $openText = null;
    /** @var array<int|string,int> position of the value per field of the outer list */
    private array $offsets = [];

    public function __construct(#[\SensitiveParameter] private readonly string $source)
    {
        $this->length = strlen($source);
    }

    /**
     * The value behind `return`, as require would return it.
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
            // Custom code only if a list is returned as well; otherwise the hint about the missing return helps more.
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

    /** Line in which the value of a field begins; null if the field does not exist. Only after read(). */
    public function lineOf(string $field): ?int
    {
        return isset($this->offsets[$field]) ? $this->line($this->offsets[$field]) : null;
    }

    private function openTag(): void
    {
        // UTF-16 ("Unicode" in the Windows editor): the advice on UTF-8 helps, the one on the missing <?php does not.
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

    /** `declare(strict_types=1);` is in many templates for PHP files and changes nothing about fixed values. */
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

    /** After the value: `;` or the closing PHP tag. After return, PHP would no longer output text behind it. */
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
        // A punctuation character where a value must be is a syntax error (double comma, missing value); everything
        // else is not a fixed value (function, variable, text without quotation marks).
        throw $this->error($c === '' || strspn($c, ',;)]=') === 1 || $this->atClosingTag() ? MailConfigError::SYNTAX : MailConfigError::BROKEN);
    }

    /** @return array<mixed> the content of a list up to its closing bracket $close */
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
                // After that there is no free number left; PHP would abort here with an error.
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
            // Only \' and \\ are special; before any other character the \ stays.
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
            // A variable is in "$name", "${…" and "{$…"; a $ or { before anything else is just a character.
            if (preg_match('/\G(?:\$[A-Za-z_\x80-\xff{]|\{\$)/', $this->source, $m, 0, $this->pos) === 1) {
                throw $this->error(MailConfigError::BROKEN);
            }
            $out .= $c;
            $this->pos++;
        }
    }

    /** A \ in "…" with what belongs to it, following PHP's rules. */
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

    /** Like PHP with \u{…}: also for the halves of surrogate pairs, which mb_chr rejects. */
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
        // A sign before something else (function, text) also ends up here and is not a fixed value.
        if (preg_match('/\G(?:[0-9.][0-9A-Za-z_.]*+(?:(?<=[eE])[+-][0-9_]++)?)/', $this->source, $m, 0, $this->pos) !== 1) {
            throw $this->error(MailConfigError::BROKEN, $start);
        }
        $this->pos += strlen($m[0]);
        $digits = '[0-9]+(?:_[0-9]+)*';
        $text = str_replace('_', '', $m[0]);
        // @: from PHP 8.6 on hexdec, bindec and octdec report a number above PHP_INT_MAX as a notice (here otherwise an exception).
        // It becomes a floating-point number as in older versions.
        $number = match (true) {
            preg_match('/^(?:0|[1-9][0-9]*(?:_[0-9]+)*)\z/', $m[0]) === 1 => $text + 0,
            preg_match('/^0[xX][0-9A-Fa-f]+(?:_[0-9A-Fa-f]+)*\z/', $m[0]) === 1 => @hexdec(substr($text, 2)),
            preg_match('/^0[bB][01]+(?:_[01]+)*\z/', $m[0]) === 1 => @bindec(substr($text, 2)),
            preg_match('/^0(?:[oO]|_)?[0-7]+(?:_[0-7]+)*\z/', $m[0]) === 1 => @octdec(ltrim($text, 'oO0') ?: '0'),
            preg_match("/^(?:(?:$digits)?\\.$digits|$digits\\.?)(?:[eE][+-]?$digits)?\\z/", $m[0]) === 1
                && preg_match('/[.eE]/', $m[0]) === 1 => (float) $text,
            default => throw $this->error(MailConfigError::SYNTAX, $start),
        };
        return $sign * $number;
    }

    /** Skips whitespace and comments; comments may contain any bytes. */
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
                // Up to the end of the line or the closing PHP tag: it takes effect even in a comment.
                $line = strcspn($this->source, "\r\n", $this->pos);
                $tag = strpos(substr($this->source, $this->pos, $line), '?>');
                $this->pos += $tag === false ? $line : $tag;
            } else {
                return;
            }
        }
    }

    /** The word at this position in lower case (PHP ignores case for return, array, true …); otherwise ''. */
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

    /** Like expect; a dot behind a value joins texts and is therefore not a fixed value. */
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
     * Error at the position $offset (otherwise here). If a text went past the end of the line before, it names that text's
     * beginning: with 'ab\' or a forgotten ' the reader does not stumble until one line later.
     */
    private function error(string $reason, ?int $offset = null): MailConfigError
    {
        return new MailConfigError($reason, null, $this->line($this->openText ?? $offset ?? $this->pos));
    }

    private function line(int $offset): int
    {
        // At the end of the file the last line with content, not the empty one behind it.
        $before = $offset >= $this->length ? rtrim($this->source, self::SPACE) : substr($this->source, 0, $offset);
        return 1 + (int) preg_match_all('/\r\n|\r|\n/', $before);
    }
}
