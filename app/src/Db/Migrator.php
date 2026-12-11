<?php

declare(strict_types=1);

namespace Tokenlore\Db;

use RuntimeException;
use Throwable;
use Tokenlore\Config\Paths;

// Spielt die nummerierten Umstellungen (app/migrations/NNNN_name.sql) in die Datenbank ein.
//
// Ablauf von migrate():
//  1. Schon auf dem neuesten Stand? Dann nichts tun (der Normalfall, ohne jede Sperre).
//  2. Sperrdatei im Datenordner (flock) nehmen: wer zuerst kommt, stellt um, die anderen warten.
//     VACUUM INTO geht nicht innerhalb einer Transaktion, deshalb hält die Sperre Sicherung
//     und Umstellung zusammen.
//  3. Stand unter der Sperre erneut lesen: wer zu spät kommt, tut nichts.
//  4. Sicherung backup-<alter Stand>-<Zeit>-<32 Hex Zufall>.sqlite (Rechte 0600) per VACUUM INTO
//     (nicht bei leerer Datenbank), erst unter einem Temp-Namen, nach Erfolg umbenannt; ohne Zeitlimit.
//  5. Alle offenen Umstellungen in EINER Transaktion (BEGIN EXCLUSIVE); der Stand wird in der
//     Transaktion noch einmal gelesen. Schlägt etwas fehl, bleibt alles wie vorher, und die gerade
//     angelegte Sicherung wird wieder gelöscht (sonst verdrängt ein ständig scheiternder Aufruf
//     die echten Sicherungen).
//  6. Nur die letzten fünf Sicherungen bleiben liegen.
//
// Ist die Datenbank NEUER als die Umstellungen im Ordner, wirft migrate() eine Exception.
//
// Nur Umstellungen aus der Packliste (install-manifest.json, Tokenlore\InstallCheck): In einer Installation zählt eine
// Datei in app/migrations/ nur, wenn sie in der Packliste steht; ihr Inhalt muss beim Einspielen zur Prüfsumme dort
// passen. Eine übrig gebliebene Datei einer älteren oder neueren Version oder eine fremde Datei läuft so nie. Ohne
// Packliste stellt eine Installation nichts um (im Betrieb hat index.php dann schon 503 geantwortet). Im Entwicklungs-Repo
// (InstallCheck::DEV_MARK neben dem Code) laufen alle Dateien des Ordners, wie in den Tests.
//
// Für Umstellungsdateien gilt: sie laufen alle in einer Transaktion. Darin sind PRAGMA foreign_keys,
// VACUUM und eigene BEGIN/COMMIT-Anweisungen nicht erlaubt bzw. wirkungslos.
final class Migrator
{
    // Höchste Nummer in app/migrations/; MigratorTest::testLatestMatchesMigrationFiles prüft das.
    public const LATEST = 11;

    private const KEEP_BACKUPS = 5;
    private const LOCK_FILE = 'migrate.lock';
    // Name einer Sicherung, solange VACUUM INTO noch schreibt (tmp-backup-<32 Hex>.sqlite).
    private const TEMP_PREFIX = 'tmp-backup-';

    private readonly string $migrationsDir;
    private readonly string $installDir;

    /**
     * $migrationsDir und $installDir nur für Tests. Der Installationsordner (Packliste, Entwicklungsmerkmal) liegt relativ
     * zum Code, nicht bei Paths::installDir(): Tests geben dort einen Ordner im Temp-Ordner an, laufen aber mit dem Code
     * des Repos.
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

    // Aktueller Stand der Datenbank; 0 für eine leere Datei.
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
     * true bei einer Datenbank vom Stand vor dem Plugin-Archiv: Stand 1, aber ohne die Tabelle device_sign_keys. Dieser
     * Stand hatte dieselbe Nummer, weil 0001 direkt geändert wurde; eine Umstellung gibt es nicht, der Betreiber richtet
     * neu ein (OldDatabaseHandlers).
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
        // Ziel ist die höchste Umstellung, die laufen darf: Eine liegengebliebene Datei mit höherer Nummer, die nicht in der
        // Packliste steht, zählt nicht. Hat die Datenbank sie schon, gilt sie als neuer als dieser Code.
        $target = $migrations === [] ? 0 : max(array_keys($migrations));
        $current = $this->currentVersion();
        if ($current > $target) {
            // Daten dürfen nie verloren gehen: eine neuere Datenbank nicht mit altem Code weiterbenutzen.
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
     * Umstellungen, die laufen dürfen: in einer Installation nur die aus der Packliste, mit ihrer Prüfsumme dort; im
     * Entwicklungs-Repo alle im Ordner (Prüfsumme null). Die Packliste wird bei jedem Aufruf gelesen (ein paar KB): Nur so
     * fällt auch eine liegengebliebene Datei mit einer Nummer über dem Stand der Datenbank auf (siehe migrate()).
     *
     * @return array<int, array{file: string, sha256: ?string}> Nummer => Datei und Prüfsumme, aufsteigend nach Nummer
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
     * Dateiname => Prüfsumme der Umstellungen aus der Packliste; null im Entwicklungs-Repo (dann gilt jede Datei).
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

    // Pfad des Umstellungsordners in der Packliste, mit „/“ am Ende (im Paket „app/migrations/“).
    private function manifestPrefix(): string
    {
        $dir = str_replace('\\', '/', rtrim($this->migrationsDir, '/\\'));
        $install = str_replace('\\', '/', $this->installDir);
        if (!str_starts_with($dir, $install . '/')) {
            throw new RuntimeException('Migrations folder is outside the installation: ' . $this->migrationsDir);
        }
        return substr($dir, strlen($install) + 1) . '/';
    }

    // Lädt install-check.php (Klasse InstallCheck) relativ zum Code; im Betrieb hat index.php sie schon geladen. Kein
    // Autoload: Die Datei liegt bewusst nicht unter app/.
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
     * Sichert die Datenbank per VACUUM INTO zuerst unter einem Temp-Namen und benennt erst nach Erfolg um: Eine
     * abgebrochene Sicherung (Zeitlimit, Absturz) sieht so nie wie eine fertige aus. Reste solcher Abbrüche
     * räumt der nächste Lauf unter der Sperre weg. Das Zeitlimit von PHP fällt dafür weg (große Datenbanken).
     */
    private function backup(int $version): string
    {
        $dir = $this->paths->dataDir();
        $this->removeTempBackups($dir);
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        // Der Zufallsanteil macht den Namen unratbar, falls der Datenordner doch einmal über das Web
        // erreichbar wäre (eine Sicherung enthält alle Daten).
        $random = bin2hex(random_bytes(16));
        $path = $dir . '/backup-' . $version . '-' . gmdate('YmdHis') . '-' . $random . '.sqlite';
        $temp = $dir . '/' . self::TEMP_PREFIX . $random . '.sqlite';
        $pdo = $this->db->pdo();
        // Unter umask 0077 anlegen, damit die Sicherung nie mit offenen Rechten existiert.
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

    /** Löscht Temp-Dateien abgebrochener Sicherungen (nur unter der Sperre aufrufen). */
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
     * @return bool false, wenn inzwischen jemand anderes umgestellt hat (dann ist nichts zu tun)
     */
    private function apply(array $migrations, int $expectedFrom): bool
    {
        $pdo = $this->db->pdo();
        $pdo->exec('BEGIN EXCLUSIVE');
        try {
            // Stand unter der Datenbanksperre noch einmal lesen: wer zu spät kommt, tut nichts.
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
                // Genau die geprüften Bytes einspielen: Wer die Datei zwischen Prüfung und Einspielen ersetzt, ändert nichts.
                if ($sha256 !== null && !hash_equals($sha256, \Tokenlore\InstallCheck::fileHash($file, $sql))) {
                    throw new RuntimeException("Migration does not match the package list: $file");
                }
                $pdo->exec($sql);
                // schema_version legt 0001 selbst an; ab da führt der Migrator die Nummer nach.
                $pdo->exec('DELETE FROM schema_version');
                $pdo->exec('INSERT INTO schema_version (version) VALUES (' . $version . ')');
            }
            $pdo->exec('COMMIT');
            return true;
        } catch (Throwable $e) {
            // Nicht über $pdo->inTransaction() entscheiden: vor PHP 8.4 kennt es BEGIN EXCLUSIVE nicht.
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
        // Neueste zuerst: höherer Stand, bei gleichem Stand die spätere Zeit.
        arsort($backups, SORT_STRING);
        foreach (array_slice(array_keys($backups), self::KEEP_BACKUPS) as $name) {
            unlink($dir . '/' . $name);
        }
    }
}
