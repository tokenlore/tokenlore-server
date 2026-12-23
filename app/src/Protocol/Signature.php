<?php

declare(strict_types=1);

namespace Tokenlore\Protocol;

// Signature of a line in the plugin's archive (section "Envelope" in protocol/doc.md): Ed25519 over
// "tokenlore-archiv-v1\n" + the bytes of the content line z, detached, 64 bytes, sent as Base64.
// It is checked over exactly the delivered text z; there is no rebuilt byte form.
final class Signature
{
    /** Prefix before the content line, so a signature never counts for something else. */
    public const PREFIX = "tokenlore-archiv-v1\n";

    /**
     * Prefix of the proof of possession when pairing (sign_public_key_proof): what is signed is this prefix, the server_id,
     * a line break and the pairing code (6 digits), with the secret part of sign_public_key.
     */
    public const PAIR_PREFIX = "tokenlore-pair-v2\n";

    /** Length of the signature as Base64 with padding (64 bytes). */
    public const BASE64_LEN = 88;

    /**
     * Reads a signature: Base64 in the standard alphabet with padding, exactly 88 characters, 64 bytes. Only the
     * canonical form is valid (encoding it again gives exactly the delivered text).
     *
     * @return string|null the 64 bytes raw; null if invalid
     */
    public static function decode(string $s): ?string
    {
        if (strlen($s) !== self::BASE64_LEN) {
            return null;
        }
        $raw = base64_decode($s, true);
        if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_BYTES || base64_encode($raw) !== $s) {
            return null;
        }
        return $raw;
    }

    /**
     * Index of the first key in $keys that the signature $sig (64 bytes raw) matches for $z; null if none matches.
     *
     * @param list<string> $keys public keys, each 32 bytes raw, in the order in which they are checked
     */
    public static function matchingKey(string $z, string $sig, array $keys): ?int
    {
        $msg = self::PREFIX . $z;
        foreach ($keys as $i => $key) {
            if (strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES && sodium_crypto_sign_verify_detached($sig, $msg, $key)) {
                return $i;
            }
        }
        return null;
    }

    /**
     * Checks the proof of possession when pairing: $proof (Base64, 64 bytes) is a signature over
     * pairProofMessage($serverId, $code) with the key $key (32 bytes raw). A proof is valid only for this server
     * and this one code; one intercepted on a different server is not valid here. If a wrong server reports the
     * server_id of this server, the plugin signs a proof for it that is valid here (finding Z7).
     */
    public static function verifyPairProof(string $serverId, string $code, string $proof, string $key): bool
    {
        $sig = self::decode($proof);
        return $sig !== null && strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            && sodium_crypto_sign_verify_detached($sig, self::pairProofMessage($serverId, $code), $key);
    }

    /** The bytes the proof of possession is signed over: PAIR_PREFIX, server_id, line break, code. */
    public static function pairProofMessage(string $serverId, string $code): string
    {
        return self::PAIR_PREFIX . $serverId . "\n" . $code;
    }
}
