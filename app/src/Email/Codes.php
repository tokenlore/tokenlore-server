<?php

declare(strict_types=1);

namespace Tokenlore\Email;

use PDO;

// Codes by mail (table account_codes, migration 0009): 8 characters from uppercase letters and digits without
// confusable characters (no 0/O, 1/I/L), displayed as XXXX-XXXX. When typing, upper and lower case, hyphens and
// whitespace do not matter (normalize). A code is valid for TTL seconds and expires after MAX_FAILURES wrong
// attempts; at most one per account and purpose, a new one replaces the old.
//
// Only HMAC-SHA256(code, salt) with a random salt per code is stored. Limit: whoever reads the database can
// try out the 31^8 possibilities of a code within its term; but then they already hold all data of the server anyway.
//
// All methods run in a transaction of the caller (PDO): issuing belongs to reserving the limit
// (CodeQuota), redeeming to the change that the code unlocks (such as confirming the address).
final class Codes
{
    public const CONFIRM = 'confirm';
    public const RESET = 'reset';
    public const PURPOSES = [self::CONFIRM, self::RESET];

    /** Validity in seconds (15 minutes), for both purposes. */
    public const TTL = 15 * 60;
    public const MAX_FAILURES = 5;
    public const LENGTH = 8;
    /** Without 0, O, 1, I and L: 31 characters. */
    public const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    private function __construct()
    {
    }

    /**
     * New code for $uid and $purpose; replaces an earlier one of the same purpose. Cleans up expired codes of all accounts.
     * Returns the code without hyphen (format() for the display).
     */
    public static function issue(PDO $pdo, int $uid, string $purpose, int $now): string
    {
        self::checkPurpose($purpose);
        $code = '';
        $max = strlen(self::ALPHABET) - 1;
        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, $max)];
        }
        $salt = random_bytes(16);
        self::purge($pdo, $now);
        $del = $pdo->prepare('delete from account_codes where user_id = ? and purpose = ?');
        $del->bindValue(1, $uid, PDO::PARAM_INT);
        $del->bindValue(2, $purpose);
        $del->execute();
        $st = $pdo->prepare('insert into account_codes (user_id, purpose, code_hash, salt, created_at, expires_at) values (?, ?, ?, ?, ?, ?)');
        $st->bindValue(1, $uid, PDO::PARAM_INT);
        $st->bindValue(2, $purpose);
        $st->bindValue(3, self::hash($code, $salt), PDO::PARAM_LOB);
        $st->bindValue(4, $salt, PDO::PARAM_LOB);
        $st->bindValue(5, $now, PDO::PARAM_INT);
        $st->bindValue(6, $now + self::TTL, PDO::PARAM_INT);
        $st->execute();
        return $code;
    }

    /**
     * Redeems the code $input for $uid and $purpose: true and deleted, when it matches, is valid and the account is not
     * blocked. Otherwise false; a wrong code counts as a failed attempt (at the MAX_FAILURES-th the code is used up). Whether
     * there was no code at all, expired or wrong: the same answer.
     */
    public static function redeem(PDO $pdo, int $uid, string $purpose, string $input, int $now): bool
    {
        $id = self::match($pdo, $uid, $purpose, $input, $now);
        if ($id === null) {
            return false;
        }
        $del = $pdo->prepare('delete from account_codes where id = ?');
        $del->bindValue(1, $id, PDO::PARAM_INT);
        $del->execute();
        return true;
    }

    /**
     * Checks the code like redeem, but does not use it ("Code prüfen" before the new password). A wrong one counts
     * likewise as a failed attempt; whoever tries it out this way hits the same limit MAX_FAILURES.
     */
    public static function check(PDO $pdo, int $uid, string $purpose, string $input, int $now): bool
    {
        return self::match($pdo, $uid, $purpose, $input, $now) !== null;
    }

    /** ID of the matching code or null; a wrong one counts as a failed attempt (common part of redeem and check). */
    private static function match(PDO $pdo, int $uid, string $purpose, string $input, int $now): ?int
    {
        self::checkPurpose($purpose);
        $st = $pdo->prepare('select c.id, c.code_hash, c.salt from account_codes c join users u on u.id = c.user_id
            where c.user_id = ? and c.purpose = ? and c.expires_at > ? and c.failed_attempts < ? and u.disabled_at is null');
        $st->bindValue(1, $uid, PDO::PARAM_INT);
        $st->bindValue(2, $purpose);
        $st->bindValue(3, $now, PDO::PARAM_INT);
        $st->bindValue(4, self::MAX_FAILURES, PDO::PARAM_INT);
        $st->execute();
        $row = $st->fetch();
        $st->closeCursor();
        if ($row === false) {
            return null;
        }
        $id = (int) $row['id'];
        if (!hash_equals((string) $row['code_hash'], self::hash(self::normalize($input), (string) $row['salt']))) {
            $up = $pdo->prepare('update account_codes set failed_attempts = failed_attempts + 1 where id = ?');
            $up->bindValue(1, $id, PDO::PARAM_INT);
            $up->execute();
            return null;
        }
        return $id;
    }

    /** Deletes the codes of $uid (all purposes or only $purpose): account blocked, address changed by the admin. */
    public static function drop(PDO $pdo, int $uid, ?string $purpose = null): void
    {
        $st = $pdo->prepare('delete from account_codes where user_id = ?' . ($purpose === null ? '' : ' and purpose = ?'));
        $st->bindValue(1, $uid, PDO::PARAM_INT);
        if ($purpose !== null) {
            self::checkPurpose($purpose);
            $st->bindValue(2, $purpose);
        }
        $st->execute();
    }

    /** Input into the stored form: uppercase letters, without hyphens and whitespace. */
    public static function normalize(string $input): string
    {
        return strtoupper((string) preg_replace('/[\s\-]+/u', '', $input));
    }

    /** Display form XXXX-XXXX. */
    public static function format(string $code): string
    {
        return substr($code, 0, 4) . '-' . substr($code, 4);
    }

    private static function hash(string $code, string $salt): string
    {
        return hash_hmac('sha256', $code, $salt, true);
    }

    private static function purge(PDO $pdo, int $now): void
    {
        $st = $pdo->prepare('delete from account_codes where expires_at <= ? or failed_attempts >= ?');
        $st->bindValue(1, $now, PDO::PARAM_INT);
        $st->bindValue(2, self::MAX_FAILURES, PDO::PARAM_INT);
        $st->execute();
    }

    private static function checkPurpose(string $purpose): void
    {
        if (!in_array($purpose, self::PURPOSES, true)) {
            throw new \InvalidArgumentException('Unknown code purpose: ' . $purpose);
        }
    }
}
