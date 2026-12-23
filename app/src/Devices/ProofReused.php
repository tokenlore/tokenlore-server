<?php

declare(strict_types=1);

namespace Tokenlore\Devices;

// The proof of possession for the signing key was already accepted once (same key, same code, for example after
// the code was reissued). Answer 400 with path sign_public_key_proof; nothing is changed, the code stays valid.
final class ProofReused extends \RuntimeException
{
    /** @param int $userId user of the code (for the security log) */
    public function __construct(public readonly int $userId)
    {
        parent::__construct('Proof of possession already used; please request a new code');
    }
}
