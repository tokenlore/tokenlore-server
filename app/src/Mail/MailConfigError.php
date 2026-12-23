<?php

declare(strict_types=1);

namespace Tokenlore\Mail;

// The file mail.local.php is missing or unusable. The message names only the reason, the field or the line, never
// a value from the file (such as the password): it appears in responses of the API.
final class MailConfigError extends \RuntimeException
{
    /** The file does not exist. */
    public const MISSING = 'missing';
    /** The file cannot be read (permissions). */
    public const UNREADABLE = 'unreadable';
    /** Syntax error (comma, quotation mark, bracket); lineNumber names the line. */
    public const SYNTAX = 'syntax';
    /** The file does not begin with `<?php`; the webserver would output the text before it (or everything). */
    public const OUTPUT = 'output';
    /** The file returns no list (`return [ … ];` is missing). */
    public const NOT_ARRAY = 'not_array';
    /**
     * Something other than a fixed value: custom PHP code, a variable in "…", text without quotation marks;
     * lineNumber names the line. Without a line: the file is far too large.
     */
    public const BROKEN = 'broken';
    /** A field is unknown (typo in the name); field names it. */
    public const UNKNOWN_FIELD = 'unknown_field';
    /** A required field is missing or empty; field names it. */
    public const MISSING_FIELD = 'missing_field';
    /** A field has an invalid value; field names it. */
    public const INVALID_FIELD = 'invalid_field';
    /** A value is not saved as UTF-8; field and lineNumber name it (for UTF-16 the whole file: without field). */
    public const ENCODING = 'encoding';
    /** A value contains a line break, a tab or another control character; field and lineNumber name it. */
    public const CONTROL_CHAR = 'control_char';
    /** A value is too long; field and lineNumber name it. */
    public const TOO_LONG = 'too_long';
    /**
     * transport 'mail', but PHP cannot finish the request before sending (neither PHP-FPM nor LiteSpeed,
     * Http\AfterResponse::finisher); field is 'transport'. mail() has no time limit: without finishing early,
     * the duration of "Passwort vergessen?" would reveal whether the address exists (success criterion 12). Depends on the server, not only on
     * the file: decided anew on every read.
     */
    public const MAIL_NEEDS_FPM = 'mail_needs_fpm';

    // lineNumber instead of line: Exception already has a property line (the line in the code that throws).
    public function __construct(public readonly string $reason, public readonly ?string $field = null, public readonly ?int $lineNumber = null)
    {
        parent::__construct('mail.local.php: ' . $reason . ($field === null ? '' : ' (' . $field . ')') . ($lineNumber === null ? '' : ' (line ' . $lineNumber . ')'));
    }

    /** @return array{reason:string, field:?string, line:?int} for API responses */
    public function toArray(): array
    {
        return ['reason' => $this->reason, 'field' => $this->field, 'line' => $this->lineNumber];
    }
}
