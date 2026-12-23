<?php

declare(strict_types=1);

namespace Tokenlore\Devices;

use Closure;
use PDO;
use PDOStatement;
use RuntimeException;
use Tokenlore\Db\Database;
use Tokenlore\Protocol\Limits;
use Tokenlore\Util\Time;

// Pairing via short code (devices/pairing.go). BEGIN IMMEDIATE replaces the global advisory lock:
// creating and redeeming run one after another, failed attempts count globally.
// Times are Unix seconds. Codes and device keys are only stored as SHA-256 (raw, 32 bytes) in the database.
// A computer stays one device per user: the identifier of the computer (device_source) is in device_sources; pairing
// with a known identifier pairs the device again instead of creating a second one. The identifier is only stored as
// HMAC with the salt of the user (storedSource), so that the same computer cannot be linked under two accounts.
final class Pairing
{
    /** Validity of a code in seconds. */
    public const CODE_TTL = 600;
    /** Failed attempts after which a code is invalid. */
    public const MAX_FAILURES = 5;
    /** Creating cleans up used and expired codes after this age (seconds after expiry). */
    private const CLEANUP_AFTER = 86400;
    private const KEY_PREFIX = 'tl_dk_';
    /** If the last delivery of the predecessor is less than this many seconds ago, it counts as in use (recent). */
    public const PREDECESSOR_RECENT = 86400;

    private readonly Closure $genCode;

    /** @param (callable(): string)|null $genCode provides the 6-digit code (default: random; replaceable for tests only) */
    public function __construct(private readonly Database $db, ?callable $genCode = null)
    {
        $this->genCode = $genCode === null
            ? static fn(): string => sprintf('%06d', random_int(0, 999_999))
            : Closure::fromCallable($genCode);
    }

    /**
     * Creates a 6-digit code; the previous active code of the user becomes invalid and no active
     * code is issued twice. Cleans up long expired codes along the way. With $deviceId the code applies to
     * this device of the user (also a blocked one) and pairs it again when redeemed.
     *
     * @return array{code:string, expires_at:int, device:array{id:int, name:string}|null}|null null: $deviceId is
     *         not a device of this user (nothing changed)
     */
    public function newCode(int $uid, int $now, ?int $deviceId = null): ?array
    {
        return $this->db->tx(function (PDO $pdo) use ($uid, $now, $deviceId): ?array {
            $device = null;
            if ($deviceId !== null) {
                $dev = $pdo->prepare('select id, name from devices where id = ? and user_id = ?');
                $dev->execute([$deviceId, $uid]);
                $row = $dev->fetch(PDO::FETCH_ASSOC);
                if ($row === false) {
                    return null;
                }
                $device = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
            }
            $pdo->prepare('update pair_codes set used_at = ? where user_id = ? and used_at is null')->execute([$now, $uid]);
            $pdo->prepare('delete from pair_codes where expires_at < ?')->execute([$now - self::CLEANUP_AFTER]);
            $taken = $pdo->prepare(
                'select exists (select 1 from pair_codes where code_hash = ? and used_at is null and expires_at > ? and failed_attempts < ?)'
            );
            for ($try = 0; $try < 20; $try++) {
                $code = ($this->genCode)();
                $hash = self::hashCode($code);
                self::bindHash($taken, $hash, $now, self::MAX_FAILURES)->execute();
                if ((int) $taken->fetchColumn() === 1) {
                    continue;
                }
                $expires = $now + self::CODE_TTL;
                $ins = $pdo->prepare('insert into pair_codes (code_hash, user_id, expires_at, device_id) values (?, ?, ?, ?)');
                self::bindHash($ins, $hash, $uid, $expires);
                $ins->bindValue(4, $deviceId, $deviceId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
                $ins->execute();
                return ['code' => $code, 'expires_at' => $expires, 'device' => $device];
            }
            throw new RuntimeException('No free code found');
        });
    }

    /**
     * Redeems a code. Searching and consuming run in a transaction with a write lock; under parallelism
     * exactly one call wins. A failed attempt counts for all active codes and stays stored.
     *
     * Which device: if the code applies to a device, it is this one (a not yet known identifier is assigned to
     * it); otherwise the device of the user with this identifier; otherwise a new device with this identifier.
     * An existing device is paired again: all keys active up to now are blocked (reason 'repaired'; already
     * blocked ones keep their reason), a block
     * on the device is lifted, operating system and architecture updated, data unchanged. The name is replaced
     * only with $nameExplicit; otherwise the previous one stays, such as a name given on the website. A new device
     * always gets $name. The salt of the user (users.source_salt) never leaves the server.
     *
     * Signing keys: $signKey goes on the new entry in device_keys (even if the device already has it on an older
     * entry); every entry from $previousSignKeys that the device does not have yet goes to device_sign_keys.
     * A key belongs to exactly one device across all users. A key reported with proof of possession is in
     * device_keys, an earlier one without proof in device_sign_keys. The current $signKey (the handler has
     * checked its proof) always comes to this device: if another device has it, as an earlier one or with proof, redeem
     * takes it away there (the newest valid proof wins, decisions Z4 a and Z7 a). redeem does
     * not take over an earlier key that another device already has; it still pairs and lists that key in
     * sign_keys_refused. If the device then has more keys than Limits::MAX_SIGN_KEYS_PER_DEVICE, the oldest
     * earlier ones are dropped (Devices::capSignKeys); the current one always stays. Every accepted proof (key and code)
     * is valid only once, even if newCode reissues the code later (pair_proofs, decision Z9 a).
     *
     * Predecessor (protocol/doc.md, "Predecessor"): if the code does not apply to a specific device, $source is unknown to the user
     * and $predecessorSource belongs to a device A of the user (via device_sources, after a merge therefore to the
     * receiving device), redeem asks back if $predecessorAnswer is missing (PredecessorQuestion, nothing changed, code and
     * proof of possession stay unused). 'same' pairs A again like a code for A; 'new' and 'later' create a new
     * device B and note the pair (B, A) in device_predecessors as 'rejected' and 'open' respectively. If no question is pending,
     * $predecessorAnswer is ignored. An entry for the pair cannot already exist here: B only exists when
     * $source is known, and then redeem does not ask.
     *
     * @param string $source identifier of the computer (device_source, checked with Validator::deviceSource)
     * @param bool $nameExplicit name explicitly chosen (device_name_explicit, plugin with --name)
     * @param string|null $signKey current signing key (sign_public_key), 32 raw bytes
     * @param list<string> $previousSignKeys earlier signing keys (sign_public_keys_previous), 32 raw bytes each
     * @param string|null $pluginVersion reported plugin version; null leaves devices.plugin_version unchanged
     * @param string|null $predecessorSource identifier of the predecessor (predecessor_source, checked with Validator::deviceSource)
     * @param 'same'|'new'|'later'|null $predecessorAnswer answer to the question (predecessor_answer)
     * @return array{device_id:int, key:string, user_id:int, repaired:bool, sign_keys_refused:list<string>} refused
     *         keys raw, in the sent order (current first), without duplicates
     * @throws BadCodeException
     * @throws SourceTaken code for a device, identifier belongs to another device of the same user (nothing changed)
     * @throws ProofReused the same key was already paired with this code (nothing changed)
     * @throws PredecessorQuestion question about the predecessor (nothing changed)
     */
    public function redeem(
        string $code,
        string $name,
        string $os,
        string $arch,
        string $source,
        int $now,
        bool $nameExplicit = false,
        ?string $signKey = null,
        array $previousSignKeys = [],
        ?string $pluginVersion = null,
        ?string $predecessorSource = null,
        ?string $predecessorAnswer = null,
    ): array {
        $result = $this->db->tx(function (PDO $pdo) use ($code, $name, $os, $arch, $source, $now, $nameExplicit, $signKey, $previousSignKeys, $pluginVersion, $predecessorSource, $predecessorAnswer): ?array {
            // Codes of blocked accounts (users.disabled_at) are not valid; they count like a wrong code.
            $find = $pdo->prepare(
                'select c.id, c.user_id, c.device_id from pair_codes c join users u on u.id = c.user_id
                  where c.code_hash = ? and c.used_at is null and c.expires_at > ? and c.failed_attempts < ?
                    and u.disabled_at is null
                  order by c.id limit 1'
            );
            self::bindHash($find, self::hashCode($code), $now, self::MAX_FAILURES)->execute();
            $row = $find->fetch();
            if ($row === false) {
                // The failed attempt is stored despite the error (the transaction ends normally).
                $pdo->prepare(
                    'update pair_codes set failed_attempts = failed_attempts + 1
                      where used_at is null and expires_at > ? and failed_attempts < ?'
                )->execute([$now, self::MAX_FAILURES]);
                return null;
            }
            $uid = (int) $row['user_id'];
            $saltSt = $pdo->prepare('select source_salt from users where id = ?');
            $saltSt->execute([$uid]);
            $salt = (string) $saltSt->fetchColumn();
            $stored = self::storedSource($source, $salt);
            $src = $pdo->prepare('select device_id from device_sources where user_id = ? and source = ?');
            $src->execute([$uid, $stored]);
            $known = $src->fetchColumn();
            $known = $known === false ? null : (int) $known;

            $deviceId = $row['device_id'] === null ? $known : (int) $row['device_id'];
            if ($row['device_id'] !== null && $known !== null && $known !== $deviceId) {
                // The exception rolls the transaction back: the code stays valid, nothing is changed.
                throw new SourceTaken($uid);
            }
            if ($signKey !== null) {
                // A proof is valid only once (decision Z9 a): the code alone is not enough for that, because newCode
                // can reissue a used code. The exception rolls back, the code stays valid.
                $fp = self::proofFingerprint($signKey, $code);
                $seen = $pdo->prepare('select exists (select 1 from pair_proofs where fingerprint = ?)');
                $seen->bindValue(1, $fp, PDO::PARAM_LOB);
                $seen->execute();
                if ((int) $seen->fetchColumn() === 1) {
                    throw new ProofReused($uid);
                }
                $seen->closeCursor();
            }
            // Predecessor only after all other checks and before noting the proof: the question uses up neither
            // code nor proof, the plugin then pairs again with both and the answer.
            $predecessor = null;
            if ($row['device_id'] === null && $known === null && $predecessorSource !== null) {
                $src->execute([$uid, self::storedSource($predecessorSource, $salt)]);
                $found = $src->fetchColumn();
                $predecessor = $found === false ? null : (int) $found;
            }
            $sent = $signKey === null ? $previousSignKeys : [$signKey, ...$previousSignKeys];
            if ($predecessor !== null && $predecessorAnswer === null) {
                $info = self::predecessorInfo($pdo, $predecessor, $now, $sent);
                // The exception rolls the transaction back: the code stays valid, nothing is changed.
                throw new PredecessorQuestion($uid, $info, self::recommendation($info));
            }
            if ($predecessor !== null && $predecessorAnswer === 'same') {
                $deviceId = $predecessor;
            }
            if ($signKey !== null) {
                $mark = $pdo->prepare('insert into pair_proofs (fingerprint, used_at) values (?, ?)');
                $mark->bindValue(1, $fp, PDO::PARAM_LOB);
                $mark->bindValue(2, $now, PDO::PARAM_INT);
                $mark->execute();
            }
            $pdo->prepare('update pair_codes set used_at = ? where id = ?')->execute([$now, $row['id']]);
            $repaired = $deviceId !== null;
            if ($repaired) {
                // Only keys active up to now get the reason 'repaired'; an already blocked one keeps time and reason.
                $pdo->prepare(
                    "update device_keys set revoked_at = ?, revoked_reason = 'repaired' where device_id = ? and revoked_at is null"
                )->execute([$now, $deviceId]);
                // coalesce(null, name) keeps the previous name.
                $pdo->prepare('update devices set name = coalesce(?, name), os = ?, arch = ?, revoked_at = null where id = ? and user_id = ?')
                    ->execute([$nameExplicit ? $name : null, $os, $arch, $deviceId, $uid]);
            } else {
                $pdo->prepare('insert into devices (user_id, name, os, arch, created_at) values (?, ?, ?, ?, ?)')
                    ->execute([$uid, $name, $os, $arch, $now]);
                $deviceId = (int) $pdo->lastInsertId();
            }
            if ($pluginVersion !== null) {
                $pdo->prepare('update devices set plugin_version = ? where id = ?')->execute([$pluginVersion, $deviceId]);
            }
            if ($predecessor !== null && !$repaired) {
                // 'new': never ask again; 'later': the website asks (part of the device list). Note sign_key_match now:
                // below B takes the current signing key as its own, afterwards A no longer has it.
                $pdo->prepare('insert into device_predecessors (user_id, device_id, predecessor_id, state, created_at, sign_key_match) values (?, ?, ?, ?, ?, ?)')
                    ->execute([$uid, $deviceId, $predecessor, $predecessorAnswer === 'later' ? 'open' : 'rejected', $now,
                        self::signKeyMatch($pdo, $predecessor, $sent) ? 1 : 0]);
            }
            if ($known === null) {
                $pdo->prepare('insert into device_sources (user_id, source, device_id) values (?, ?, ?)')
                    ->execute([$uid, $stored, $deviceId]);
            }
            $key = self::KEY_PREFIX . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            // Bind as BLOB: the data intake searches for the hash as BLOB, and TEXT is never equal to BLOB in SQLite.
            $refused = [];
            $current = null;
            // Keys the device already has; they do not come twice to device_sign_keys.
            $own = array_fill_keys(Devices::signKeysIn($pdo, $deviceId), true);
            if ($signKey !== null) {
                $own[$signKey] = true;
                // The newest valid proof wins: other devices lose the key, as an earlier one without
                // proof (decision Z4 a) and likewise with proof (decision Z7 a). Replaying fails
                // on pair_proofs (above), even if the same code is reissued.
                $take = $pdo->prepare('delete from device_sign_keys where device_id <> ? and sign_public_key = ?');
                $drop = $pdo->prepare('update device_keys set sign_public_key = null where device_id <> ? and sign_public_key = ?');
                foreach ([$take, $drop] as $st) {
                    $st->bindValue(1, $deviceId, PDO::PARAM_INT);
                    $st->bindValue(2, $signKey, PDO::PARAM_LOB);
                    $st->execute();
                }
                $current = $signKey;
            }
            $st = $pdo->prepare('insert into device_keys (key_hash, device_id, created_at, sign_public_key) values (?, ?, ?, ?)');
            $st->bindValue(1, Devices::hashKey($key), PDO::PARAM_LOB);
            $st->bindValue(2, $deviceId, PDO::PARAM_INT);
            $st->bindValue(3, $now, PDO::PARAM_INT);
            $st->bindValue(4, $current, $current === null ? PDO::PARAM_NULL : PDO::PARAM_LOB);
            $st->execute();
            $add = $pdo->prepare('insert into device_sign_keys (sign_public_key, device_id, created_at) values (?, ?, ?)');
            foreach ($previousSignKeys as $prev) {
                if (in_array($prev, $refused, true)) {
                    continue;
                }
                if (self::signKeyOwnedElsewhere($pdo, $prev, $deviceId)) {
                    $refused[] = $prev;
                    continue;
                }
                if (isset($own[$prev])) {
                    continue;
                }
                $own[$prev] = true;
                $add->bindValue(1, $prev, PDO::PARAM_LOB);
                $add->bindValue(2, $deviceId, PDO::PARAM_INT);
                $add->bindValue(3, $now, PDO::PARAM_INT);
                $add->execute();
            }
            Devices::capSignKeys($pdo, $deviceId);
            return [
                'device_id' => $deviceId,
                'key' => $key,
                'user_id' => $uid,
                'repaired' => $repaired,
                'sign_keys_refused' => $refused,
            ];
        });
        return $result ?? throw new BadCodeException();
    }

    /**
     * Value for device_sources.source: hex HMAC-SHA256 of the identifier of the computer, the key is the salt of the user
     * (users.source_salt, raw). 64 hex characters, lowercase.
     */
    public static function storedSource(string $source, string $salt): string
    {
        return hash_hmac('sha256', $source, $salt);
    }

    /**
     * Details about the predecessor A for the question, field names as in the protocol. recent: last delivery less than
     * PREDECESSOR_RECENT seconds before $now; sign_key_match: one of the sent signing keys is one of A
     * (whether at a device key, blocked or as an earlier one).
     *
     * Same computation for the question on the website (Devices::predecessorHints).
     *
     * @param list<string> $sent sent signing keys, 32 raw bytes
     * @return array{device_id:int, name:string, last_seen_at:string|null, os:string, arch:string, recent:bool, sign_key_match:bool}
     */
    public static function predecessorInfo(PDO $pdo, int $deviceId, int $now, array $sent): array
    {
        $st = $pdo->prepare('select name, os, arch, last_seen_at from devices where id = ?');
        $st->execute([$deviceId]);
        $d = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();
        $seen = $d['last_seen_at'] === null ? null : (int) $d['last_seen_at'];
        return [
            'device_id' => $deviceId,
            'name' => (string) $d['name'],
            'last_seen_at' => $seen === null ? null : Time::isoMs($seen * 1000),
            'os' => (string) $d['os'],
            'arch' => (string) $d['arch'],
            'recent' => $seen !== null && $now - $seen < self::PREDECESSOR_RECENT,
            'sign_key_match' => self::signKeyMatch($pdo, $deviceId, $sent),
        ];
    }

    /**
     * Recommendation for the question about the predecessor: if A delivered recently (recent), it seems still in use, so
     * 'new'; otherwise 'same'. Only the recommendation depends on this, the user decides.
     *
     * @param array{recent:bool} $info details about A (predecessorInfo)
     * @return 'same'|'new'
     */
    public static function recommendation(array $info): string
    {
        return $info['recent'] ? 'new' : 'same';
    }

    /**
     * true if one of the signing keys $sent (32 raw bytes) belongs to device $deviceId, whether at a
     * device key, blocked or as an earlier one.
     *
     * @param list<string> $sent
     */
    private static function signKeyMatch(PDO $pdo, int $deviceId, array $sent): bool
    {
        return $sent !== [] && array_intersect($sent, Devices::signKeysIn($pdo, $deviceId)) !== [];
    }

    /** true if another device than $deviceId (whichever user) already has the signing key. */
    private static function signKeyOwnedElsewhere(PDO $pdo, string $signKey, int $deviceId): bool
    {
        $st = $pdo->prepare(
            'select exists (select 1 from device_keys where device_id <> ? and sign_public_key = ?)'
            . ' or exists (select 1 from device_sign_keys where device_id <> ? and sign_public_key = ?)'
        );
        self::bindKeyPair($st, $deviceId, $signKey)->execute();
        return (int) $st->fetchColumn() === 1;
    }

    /** Binds device and signing key (BLOB) twice in a row: positions 1/2 and 3/4. */
    private static function bindKeyPair(PDOStatement $st, int $deviceId, string $signKey): PDOStatement
    {
        foreach ([1, 3] as $i) {
            $st->bindValue($i, $deviceId, PDO::PARAM_INT);
            $st->bindValue($i + 1, $signKey, PDO::PARAM_LOB);
        }
        return $st;
    }

    /**
     * Fingerprint of a proof of possession for pair_proofs: SHA-256 (raw) over signing key (32 bytes) and code. The
     * proof signs prefix, server_id and code; server_id is fixed per server, so key and code determine it.
     * Ed25519 signs deterministically, and libsodium only accepts the canonical form.
     */
    private static function proofFingerprint(string $signKey, string $code): string
    {
        return hash('sha256', $signKey . $code, true);
    }

    private static function hashCode(string $code): string
    {
        return hash('sha256', $code, true);
    }

    /** Binds the code hash as BLOB (like key_hash) at position 1 and the numbers after it as INTEGER. */
    private static function bindHash(PDOStatement $st, string $hash, int ...$ints): PDOStatement
    {
        $st->bindValue(1, $hash, PDO::PARAM_LOB);
        foreach ($ints as $i => $v) {
            $st->bindValue($i + 2, $v, PDO::PARAM_INT);
        }
        return $st;
    }
}
