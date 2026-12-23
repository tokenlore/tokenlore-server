<?php

declare(strict_types=1);

namespace Tokenlore\Db;

use LogicException;
use PDO;
use Throwable;

// A SQLite connection with the server settings: WAL, wait time when the database is busy
// instead of an immediate error, foreign keys on, errors as exceptions.
final class Database
{
    private ?PDO $pdo;

    // true while tx() is running.
    private bool $inTx = false;

    private function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public static function open(string $file): self
    {
        $isNew = !file_exists($file);
        if ($isNew) {
            // Create the new file with 0600 right away instead of tightening it afterwards (no window with open permissions).
            $oldUmask = umask(0077);
            try {
                touch($file);
            } finally {
                umask($oldUmask);
            }
            self::restrictToOwner($file);
        } else {
            self::tightenExisting($file);
        }
        $pdo = new PDO('sqlite:' . $file, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        // busy_timeout first: even switching to WAL needs a lock.
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('PRAGMA journal_mode = WAL');
        // FULL instead of NORMAL: committed data should not be lost even in a power failure.
        $pdo->exec('PRAGMA synchronous = FULL');
        $pdo->exec('PRAGMA foreign_keys = ON');
        // The WAL and SHM files are only created at the first access; SQLite creates them with the permissions of the
        // database file, so also 0600 (MigratorTest::testBackupAndDatabaseAreOwnerOnly).
        return new self($pdo);
    }

    // Make the file readable only for the owner (0600). Windows does not have this; there a
    // failure has no consequence, everywhere else it is an error.
    public static function restrictToOwner(string $file): void
    {
        if (!@chmod($file, 0600) && PHP_OS_FAMILY !== 'Windows') {
            throw new \RuntimeException('Cannot set file permissions (0600): ' . $file);
        }
    }

    /**
     * Bring an existing file (including WAL and SHM, if present) whose permissions are wider than 0600 (perhaps created by
     * an FTP program or an older version) to 0600; tighter ones (0400) stay. Windows skips this.
     * If the file belongs to another user, chmod fails: that is no reason here to cripple the server
     * (the database keeps running), it only goes into the error log.
     */
    private static function tightenExisting(string $file): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return;
        }
        foreach ([$file, $file . '-wal', $file . '-shm'] as $path) {
            clearstatcache(true, $path);
            $perms = @fileperms($path);
            if ($perms === false || ($perms & 0177) === 0) {
                continue;
            }
            try {
                self::restrictToOwner($path);
            } catch (\RuntimeException $e) {
                error_log($e->getMessage());
            }
        }
    }

    public function pdo(): PDO
    {
        return $this->pdo ?? throw new LogicException('The database connection is closed.');
    }

    // Closes the connection (releases the file, important on Windows before deleting).
    public function close(): void
    {
        $this->pdo = null;
    }

    /**
     * Runs $fn in a transaction: return value on success, rollback and rethrow on
     * an exception. $fn gets the PDO connection. Default is BEGIN IMMEDIATE (write lock
     * right at the start, with wait time); with $immediate = false a pure read (BEGIN).
     * Nesting is not allowed.
     *
     * Note: if $fn itself catches a SQLite error that has already aborted the transaction (such as
     * SQLITE_FULL or SQLITE_IOERR), all further statements from $fn run in autocommit, that is
     * individually and no longer atomically; the final COMMIT then fails. Therefore do not catch SQL errors in $fn
     * but let them through.
     */
    public function tx(callable $fn, bool $immediate = true): mixed
    {
        $pdo = $this->pdo();
        // Before PHP 8.4, PDO::inTransaction() only knows transactions from PDO::beginTransaction(), not ones started via
        // exec('BEGIN …'); hence our own marker.
        if ($this->inTransaction()) {
            throw new LogicException('Transactions cannot be nested.');
        }
        $pdo->exec($immediate ? 'BEGIN IMMEDIATE' : 'BEGIN');
        $this->inTx = true;
        try {
            $result = $fn($pdo);
            $pdo->exec('COMMIT');
            return $result;
        } catch (Throwable $e) {
            self::rollbackQuietly($pdo);
            throw $e;
        } finally {
            $this->inTx = false;
        }
    }

    // true while tx() is running or a transaction via PDO::beginTransaction() is open.
    public function inTransaction(): bool
    {
        return $this->inTx || $this->pdo()->inTransaction();
    }

    /**
     * Rollback after an error, without throwing itself: the original exception is the more important one.
     * Before 8.4 PDO does not say whether a transaction is still open (and SQLite aborts it on its own for some
     * errors); therefore always try, "no transaction active" is then not an error.
     */
    public static function rollbackQuietly(PDO $pdo): void
    {
        try {
            $pdo->exec('ROLLBACK');
        } catch (Throwable) {
            // see above
        }
    }
}
