<?php

declare(strict_types=1);

namespace Tokenlore\Auth;

// Password hashes with Argon2id in PHC format, parameters like internal/auth/password.go
// (64 MiB, 3 passes, 2 threads, 16 bytes salt, 32 bytes key). Hashes from the Go server stay valid.
final class Password
{
    private const MEMORY_KIB = 65536;
    private const TIME = 3;
    private const THREADS = 2;

    // Only for the tests (see useTestCostInTests): 1 MiB, one pass.
    private const TEST_MEMORY_KIB = 1024;
    private const TEST_TIME = 1;

    private static bool $testCost = false;

    /**
     * Only for the tests: tests/bootstrap.php uses this to switch on small parameters, because a hash with 64 MiB and three
     * passes costs about 0.1 s and otherwise makes up over half of the test run time. Applies only within the running
     * process; no request, environment variable or setting can set it; in operation nobody calls it (a
     * test checks that it does not occur outside tests/). verify() always takes the parameters from the hash.
     */
    public static function useTestCostInTests(): void
    {
        self::$testCost = true;
    }

    public static function testCostActive(): bool
    {
        return self::$testCost;
    }

    public static function hash(string $pw): string
    {
        // With libsodium as the basis PHP only knows one thread; the result stays Argon2id with p=1.
        $threads = PASSWORD_ARGON2_PROVIDER === 'standard' ? self::THREADS : 1;
        return password_hash($pw, PASSWORD_ARGON2ID, [
            'memory_cost' => self::$testCost ? self::TEST_MEMORY_KIB : self::MEMORY_KIB,
            'time_cost' => self::$testCost ? self::TEST_TIME : self::TIME,
            'threads' => $threads,
        ]);
    }

    /**
     * Checks $pw against an Argon2id hash; the parameters come from the hash itself. Other formats
     * and parameters outside the bounds (protection against tampered hashes) give false.
     */
    public static function verify(string $hash, string $pw): bool
    {
        if (!preg_match('/^\$argon2id\$v=19\$m=(\d{1,7}),t=(\d{1,2}),p=(\d{1,2})\$([A-Za-z0-9+\/]+)\$([A-Za-z0-9+\/]+)\z/', $hash, $m)) {
            return false;
        }
        [$mem, $time, $threads] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        if ($mem === 0 || $mem > 1 << 20 || $time === 0 || $time > 20 || $threads === 0 || $threads > 32) {
            return false;
        }
        // Base64 without padding: 4 characters are 3 bytes. Key 16 to 64 bytes like on the Go server.
        $keyLen = intdiv(strlen($m[5]) * 3, 4);
        if ($keyLen < 16 || $keyLen > 64) {
            return false;
        }
        return password_verify($pw, $hash);
    }
}
