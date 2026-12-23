<?php

declare(strict_types=1);

namespace Tokenlore\Devices;

// Question about the predecessor when pairing (protocol/doc.md, "Predecessor"): the computer is new, but its configuration folder
// comes from device A of the same user, and there is no answer yet for the pair. Answer 409
// {"error":"predecessor_question","predecessor":{…},"recommended":…}; nothing is changed, the code stays valid.
final class PredecessorQuestion extends \RuntimeException
{
    /**
     * @param int $userId user of the code (for the security log)
     * @param array{device_id:int, name:string, last_seen_at:string|null, os:string, arch:string, recent:bool, sign_key_match:bool} $predecessor
     *        details about A, field names as in the protocol
     * @param 'same'|'new' $recommended
     */
    public function __construct(
        public readonly int $userId,
        public readonly array $predecessor,
        public readonly string $recommended,
    ) {
        parent::__construct('predecessor_question');
    }
}
