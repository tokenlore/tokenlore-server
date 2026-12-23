<?php

declare(strict_types=1);

namespace Tokenlore\Setup;

// A file that someone puts into the data folder via FTP, as proof that they own the server
// (emergency access: reset-admin.txt, setup: setup-code.txt). It must contain exactly one expected code.
final class ProofFile
{
    /** Nothing more is ever read from the file. */
    public const MAX_BYTES = 1024;
    /** Leeway for a file whose timestamp (clock of the FTP program) runs a bit ahead. */
    private const FUTURE_SKEW = 300;

    /**
     * The file is a regular file (no symlink, no directory), at most MAX_BYTES in size, younger than
     * $ttl seconds and contains exactly $code (whitespace and a UTF-8 BOM at the edges do not count). Compared in
     * constant time via the hashes.
     */
    public static function matches(string $path, string $code, int $now, int $ttl): bool
    {
        $st = self::regularFile($path);
        if ($st === null || $st['size'] > self::MAX_BYTES || $st['mtime'] > $now + self::FUTURE_SKEW) {
            return false;
        }
        if ($now - $st['mtime'] >= $ttl) {
            return false;
        }
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return false;
        }
        try {
            // The same file as checked (not swapped in the meantime for a symlink or something else).
            $opened = fstat($fh);
            if ($opened === false || ($opened['mode'] & 0170000) !== 0100000
                || $opened['ino'] !== $st['ino'] || $opened['dev'] !== $st['dev']) {
                return false;
            }
            $data = fread($fh, self::MAX_BYTES + 1);
        } finally {
            fclose($fh);
        }
        if ($data === false || strlen($data) > self::MAX_BYTES) {
            return false;
        }
        $data = trim($data);
        if (str_starts_with($data, "\xEF\xBB\xBF")) {
            $data = trim(substr($data, 3));
        }
        return hash_equals(hash('sha256', $data), hash('sha256', $code));
    }

    /** true if the file is a regular file that is older than $ttl seconds. */
    public static function stale(string $path, int $now, int $ttl): bool
    {
        $st = self::regularFile($path);
        return $st !== null && $now - $st['mtime'] >= $ttl;
    }

    /** Deletes the file if it is a regular file; a symlink or its target stay untouched. */
    public static function remove(string $path): void
    {
        if (self::regularFile($path) !== null) {
            @unlink($path);
        }
    }

    /**
     * lstat of the file, if it is a regular file and not a symlink; otherwise null.
     *
     * @return array<string,int>|null
     */
    private static function regularFile(string $path): ?array
    {
        clearstatcache(true, $path);
        if (is_link($path)) {
            return null;
        }
        $st = @lstat($path);
        if ($st === false || ($st['mode'] & 0170000) !== 0100000) {
            return null;
        }
        return $st;
    }
}
