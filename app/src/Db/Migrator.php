<?php

declare(strict_types=1);

namespace Tokenlore\Db;

use RuntimeException;
use Throwable;
use Tokenlore\Config\Paths;

// Applies the numbered migrations (app/migrations/NNNN_name.sql) to the database.
//
// Flow of migrate():
//  1. Already up to date? Then do nothing (the normal case, without any lock).
//  2. Take the lock file in the data folder (flock): whoever comes first migrates, the others wait.
//     VACUUM INTO does not work inside a transaction, so the lock keeps backup
//     and migration together.
//  3. Read the state again under the lock: whoever comes too late does nothing.
//  4. Backup backup-<old state>-<time>-<32 hex random>.sqlite (permissions 0600) via VACUUM INTO
//     (not for an empty database), first under a temp name, renamed after success; without a time limit.
//  5. All open migrations in ONE transaction (BEGIN EXCLUSIVE); the state is read once more inside the
//     transaction. If something fails, everything stays as before, and the backup just
//     created is deleted again (otherwise a constantly failing call would push out
//     the real backups).
//  6. Only the last five backups are kept.
//
// If the database is NEWER than the migrations in the folder, migrate() throws an exception.
//
// Only migrations from the package list (install-manifest.json, Tokenlore\InstallCheck): in an installation a file in
// app/migrations/ counts only if it is in the package list; its content must match the checksum there when it is
// applied. So a leftover file of an older or newer version or an unrelated file never runs. Without a
// package list an installation migrates nothing (in operation index.php has already answered 503 by then). In the
// development repo (InstallCheck::DEV_MARK next to the code) all files of the folder run, as in the tests.
//
// For migration files: they all run in one transaction. PRAGMA foreign_keys,
// VACUUM and BEGIN/COMMIT statements of their own are not allowed or have no effect inside it.
final class Migrator
{
    // Highest number in app/migrations/; MigratorTest::testLatestMatchesMigrationFiles checks this.
    public const LATEST = 13;

    private const KEEP_BACKUPS = 5;
    private const LOCK_FILE = 'migrate.lock';
    // Name of a backup while VACUUM INTO is still writing (tmp-backup-<32 hex>.sqlite).
    private const TEMP_PREFIX = 'tmp-backup-';

    private readonly string $migrationsDir;
    private readonly string $installDir;

    /**
     * $migrationsDir and $installDir only for tests. The installation folder (package list, development mark) lies relative
     * to the code, not at Paths::installDir(): tests specify a folder in the temp folder there but run with the code
     * of the repo.
     */
    public function __construct(
        private readonly Database $db,
        private readonly Paths $paths,
        ?string $migrationsDir = null,
        ?string $installDir = null,
    ) {
        $this->migrationsDir = $migrationsDir ?? dirname(__DIR__, 2) . '/migrations';
        $this->installDir = rtrim($installDir ?? dirname(__DIR__, 3), '/\\');
    }

    // Current state of the database; 0 for an empty file.
    public function currentVersion(): int
    {
        $pdo = $this->db->pdo();
        $exists = $pdo->query("select 1 from sqlite_master where type = 'table' and name = 'schema_version'")->fetchColumn();
        if ($exists === false) {
            return 0;
        }
        return (int) $pdo->query('select max(version) from schema_version')->fetchColumn();
    }

    /**
     * true for a database from the state before the plugin archive: state 1, but without the table device_sign_keys. This
     * state had the same number because 0001 was changed directly; there is no migration, the operator sets up
     * again from scratch (OldDatabaseHandlers).
     */
    public function isPreArchive(): bool
    {
        if ($this->currentVersion() < 1) {
            return false;
        }
        $st = $this->db->pdo()->query("select 1 from sqlite_master where type = 'table' and name = 'device_sign_keys'");
        return $st->fetchColumn() === false;
    }

    public function migrate(): void
    {
        $migrations = $this->migrations();
        // The target is the highest migration that may run: a leftover file with a higher number that is not in the
        // package list does not count. If the database already has it, it counts as newer than this code.
        $target = $migrations === [] ? 0 : max(array_keys($migrations));
        $current = $this->currentVersion();
        if ($current > $target) {
            // Data must never be lost: do not keep using a newer database with old code.
            throw new RuntimeException(
                "Database is newer than this tokenlore version (schema $current, known up to $target) – please install the newer version."
            );
        }
        if ($current === $target) {
            return;
        }

        $lock = $this->lock();
        try {
            $from = $this->currentVersion();
            if ($from >= $target) {
                return;
            }
            $backup = $from > 0 ? $this->backup($from) : null;
            try {
                $applied = $this->apply($migrations, $from);
            } catch (Throwable $e) {
                $this->discard($backup);
                throw $e;
            }
            if (!$applied) {
                $this->discard($backup);
                return;
            }
            $this->pruneBackups();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Migrations that may run: in an installation only those from the package list, with their checksum there; in the
     * development repo all in the folder (checksum null). The package list is read on every call (a few KB): only this way
     * a leftover file with a number above the state of the database is noticed too (see migrate()).
     *
     * @return array<int, array{file: string, sha256: ?string}> number => file and checksum, ascending by number
     */
    private function migrations(): array
    {
        if (!is_dir($this->migrationsDir)) {
            throw new RuntimeException('Migrations folder missing: ' . $this->migrationsDir);
        }
        $listed = $this->listedMigrations();
        $found = [];
        foreach (scandir($this->migrationsDir) ?: [] as $name) {
            if (preg_match('/^(\d{4})_[a-z0-9_]+\.sql$/', $name, $m) !== 1) {
                continue;
            }
            if ($listed !== null && !isset($listed[$name])) {
                continue;
            }
            $version = (int) $m[1];
            if (isset($found[$version])) {
                throw new RuntimeException("Two migrations with number $version.");
            }
            $found[$version] = ['file' => $this->migrationsDir . '/' . $name, 'sha256' => $listed[$name] ?? null];
        }
        ksort($found);
        return $found;
    }

    /**
     * File name => checksum of the migrations from the package list; null in the development repo (then every file counts).
     *
     * @return array<string, string>|null
     */
    private function listedMigrations(): ?array
    {
        if (is_file($this->installDir . '/' . self::devMark())) {
            return null;
        }
        $prefix = $this->manifestPrefix();
        $files = \Tokenlore\InstallCheck::manifestFiles($this->installDir);
        if ($files === null) {
            throw new RuntimeException('Package list missing or unreadable: ' . $this->installDir . '/' . \Tokenlore\InstallCheck::MANIFEST);
        }
        $listed = [];
        foreach ($files as $file) {
            if (str_starts_with($file['path'], $prefix) && !str_contains(substr($file['path'], strlen($prefix)), '/')) {
                $listed[substr($file['path'], strlen($prefix))] = $file['sha256'];
            }
        }
        return $listed;
    }

    // Path of the migrations folder in the package list, with "/" at the end (in the package "app/migrations/").
    private function manifestPrefix(): string
    {
        $dir = str_replace('\\', '/', rtrim($this->migrationsDir, '/\\'));
        $install = str_replace('\\', '/', $this->installDir);
        if (!str_starts_with($dir, $install . '/')) {
            throw new RuntimeException('Migrations folder is outside the installation: ' . $this->migrationsDir);
        }
        return substr($dir, strlen($install) + 1) . '/';
    }

    // Loads install-check.php (class InstallCheck) relative to the code; in operation index.php has already loaded it. No
    // autoload: the file is deliberately not under app/.
    private static function devMark(): string
    {
        if (!class_exists(\Tokenlore\InstallCheck::class, false)) {
            require_once dirname(__DIR__, 3) . '/install-check.php';
        }
        return \Tokenlore\InstallCheck::DEV_MARK;
    }

    /** @return resource */
    private function lock()
    {
        $path = $this->paths->dataDir() . '/' . self::LOCK_FILE;
        $handle = fopen($path, 'c');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new RuntimeException('Cannot use the lock file in the data folder: ' . $path);
        }
        return $handle;
    }

    /**
     * Backs up the database via VACUUM INTO first under a temp name and only renames after success: an
     * aborted backup (time limit, crash) thus never looks like a finished one. Remnants of such aborts
     * are cleaned up by the next run under the lock. PHP's time limit is lifted for the backup (large databases).
     */
    private function backup(int $version): string
    {
        $dir = $this->paths->dataDir();
        $this->removeTempBackups($dir);
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        // The random part makes the name unguessable, in case the data folder ever becomes reachable over the web
        // (a backup contains all data).
        $random = bin2hex(random_bytes(16));
        $path = $dir . '/backup-' . $version . '-' . gmdate('YmdHis') . '-' . $random . '.sqlite';
        $temp = $dir . '/' . self::TEMP_PREFIX . $random . '.sqlite';
        $pdo = $this->db->pdo();
        // Create under umask 0077 so that the backup never exists with open permissions.
        $oldUmask = umask(0077);
        try {
            $pdo->exec('VACUUM INTO ' . $pdo->quote($temp));
            Database::restrictToOwner($temp);
            if (!rename($temp, $path)) {
                throw new RuntimeException('Cannot rename the backup: ' . $temp);
            }
        } catch (Throwable $e) {
            $this->removeTempBackups($dir);
            throw $e;
        } finally {
            umask($oldUmask);
        }
        return $path;
    }

    /** Deletes temp files from aborted backups (only call under the lock). */
    private function removeTempBackups(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $name) {
            if (preg_match('/^' . self::TEMP_PREFIX . '[0-9a-f]{32}\.sqlite(-journal|-wal|-shm)?$/', $name) === 1) {
                @unlink($dir . '/' . $name);
            }
        }
    }

    private function discard(?string $backup): void
    {
        if ($backup !== null && is_file($backup)) {
            unlink($backup);
        }
    }

    /**
     * @param array<int, array{file: string, sha256: ?string}> $migrations
     * @return bool false if someone else has migrated in the meantime (then there is nothing to do)
     */
    private function apply(array $migrations, int $expectedFrom): bool
    {
        $pdo = $this->db->pdo();
        $pdo->exec('BEGIN EXCLUSIVE');
        try {
            // Read the state once more under the database lock: whoever comes too late does nothing.
            $current = $this->currentVersion();
            if ($current !== $expectedFrom) {
                $pdo->exec('ROLLBACK');
                return false;
            }
            foreach ($migrations as $version => ['file' => $file, 'sha256' => $sha256]) {
                if ($version <= $current) {
                    continue;
                }
                $sql = @file_get_contents($file);
                if ($sql === false) {
                    throw new RuntimeException("Cannot read migration: $file");
                }
                // Apply exactly the checked bytes: whoever replaces the file between check and applying changes nothing.
                if ($sha256 !== null && !hash_equals($sha256, \Tokenlore\InstallCheck::fileHash($file, $sql))) {
                    throw new RuntimeException("Migration does not match the package list: $file");
                }
                $pdo->exec($sql);
                // schema_version is created by 0001 itself; from then on the Migrator keeps the number up to date.
                $pdo->exec('DELETE FROM schema_version');
                $pdo->exec('INSERT INTO schema_version (version) VALUES (' . $version . ')');
            }
            $pdo->exec('COMMIT');
            return true;
        } catch (Throwable $e) {
            // Do not decide via $pdo->inTransaction(): before PHP 8.4 it does not know BEGIN EXCLUSIVE.
            Database::rollbackQuietly($pdo);
            throw $e;
        }
    }

    private function pruneBackups(): void
    {
        $dir = $this->paths->dataDir();
        $backups = [];
        foreach (scandir($dir) ?: [] as $name) {
            if (preg_match('/^backup-(\d+)-(\d{14})-[0-9a-f]{32}\.sqlite$/', $name, $m) === 1) {
                $backups[$name] = sprintf('%010d-%s', (int) $m[1], $m[2]);
            }
        }
        // Newest first: higher state, at the same state the later time.
        arsort($backups, SORT_STRING);
        foreach (array_slice(array_keys($backups), self::KEEP_BACKUPS) as $name) {
            unlink($dir . '/' . $name);
        }
    }
}
