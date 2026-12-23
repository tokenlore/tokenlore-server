<?php

declare(strict_types=1);

namespace Tokenlore\Config;

use RuntimeException;

// Where the server puts its files: install folder and data folder.
// The data folder is <install>/data by default; a file <install>/config.local.php with
// `return ['data_dir' => '/path'];` moves it (e.g. outside the webroot).
final class Paths
{
    private function __construct(
        private readonly string $installDir,
        private readonly string $dataDir,
    ) {
    }

    public static function fromInstallDir(string $installDir): self
    {
        $install = self::trimSeparator($installDir);
        $data = $install . '/data';

        $local = $install . '/config.local.php';
        if (is_file($local)) {
            $config = require $local;
            if (!is_array($config)) {
                throw new RuntimeException('config.local.php must return an array.');
            }
            if (array_key_exists('data_dir', $config)) {
                if (!is_string($config['data_dir']) || trim($config['data_dir']) === '') {
                    throw new RuntimeException('data_dir in config.local.php must be a non-empty path.');
                }
                $dir = self::trimSeparator($config['data_dir']);
                // Relative entries apply from the install folder, not from the process working folder.
                $data = self::isAbsolute($dir) ? $dir : $install . '/' . $dir;
            }
        }

        return new self($install, $data);
    }

    public function installDir(): string
    {
        return $this->installDir;
    }

    public function dataDir(): string
    {
        return $this->dataDir;
    }

    // The one database file tokenlore-*.sqlite in the data folder; null if there is none.
    public function databaseFile(): ?string
    {
        if (!is_dir($this->dataDir)) {
            return null;
        }
        $found = [];
        foreach (scandir($this->dataDir) ?: [] as $name) {
            if (preg_match('/^tokenlore-.+\.sqlite$/', $name) === 1 && is_file($this->dataDir . '/' . $name)) {
                $found[] = $name;
            }
        }
        if (count($found) > 1) {
            throw new RuntimeException(
                'More than one database in the data folder (' . implode(', ', $found) . '). There must be only one.'
            );
        }
        return $found === [] ? null : $this->dataDir . '/' . $found[0];
    }

    // Path for a new database. The random part makes the name unguessable, in case the
    // data folder ever becomes reachable over the web.
    public function newDatabaseFile(): string
    {
        return $this->dataDir . '/tokenlore-' . bin2hex(random_bytes(16)) . '.sqlite';
    }

    private static function trimSeparator(string $path): string
    {
        $trimmed = rtrim($path, '/\\');
        return $trimmed === '' ? $path : $trimmed;
    }

    private static function isAbsolute(string $path): bool
    {
        return $path[0] === '/' || $path[0] === '\\' || preg_match('/^[A-Za-z]:[\/\\\\]/', $path) === 1;
    }
}
