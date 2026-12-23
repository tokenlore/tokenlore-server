<?php

declare(strict_types=1);

namespace Tokenlore\Ingest;

// Invalid delivery batch (ValidationError in the Go server): path of the first bad field and a fixed message.
// Messages only name the field path and what is wrong with it, never the value. $reason (empty: none) marks a case
// that the plugin should recognize, regardless of the wording of the message.
final class IngestError extends \RuntimeException
{
    /** Signature does not match any key of the device: usually another device has taken it over (protocol/doc.md). */
    public const REASON_SIGN_KEY_UNKNOWN = 'sign_key_unknown';

    public function __construct(
        public readonly string $path,
        public readonly string $msg,
        public readonly int $status = 400,
        public readonly string $reason = '',
    ) {
        parent::__construct($path === '' ? $msg : $path . ': ' . $msg);
    }
}
