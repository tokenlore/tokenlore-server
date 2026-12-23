<?php

declare(strict_types=1);

namespace Tokenlore\Setup;

use Closure;
use RuntimeException;
use Tokenlore\Auth\Users;
use Tokenlore\Config\Paths;
use Tokenlore\Config\ServerSettings;
use Tokenlore\Db\Database;
use Tokenlore\Db\Migrator;
use Tokenlore\Http\ErrorCode;
use Tokenlore\Http\Request;
use Tokenlore\RateLimit\Network;

// Setup in the browser: when it is needed, what it creates and the checks via self-fetch.
// The page for it is in Handlers\SetupHandlers. There is no login and no rate limit (both
// need the database, which does not exist yet); setup is only open as long as no account exists,
// and it requires a proof file in the data folder (PROOF_FILE), which only the owner can put there via FTP.
final class Setup
{
    /** Error text of the API (503) before setup; rewriteWorks() recognizes from it that the application answers. */
    public const NOT_READY = ErrorCode::MESSAGES['setup_incomplete'];

    // Results of dataFolderExposure().
    public const EXPOSED = 'exposed';
    public const SAFE = 'protected';
    public const UNKNOWN = 'unknown';
    public const OUTSIDE = 'outside';

    /** Header of the self-fetch on healthz: no secret, only a mark whether the header reaches PHP. */
    public const PROBE_AUTHORIZATION = 'Bearer tl_probe';

    /**
     * Proof that the visitor owns the server: this file in the data folder must contain the code of the page
     * (proofCode). Otherwise anyone who finds the fresh address first would set up the admin account.
     */
    public const PROOF_FILE = 'setup-code.txt';
    /** How long an uploaded proof file is valid. */
    public const PROOF_TTL = 86400;

    private const SQLITE_MAGIC = "SQLite format 3\0";
    private const LOCK_FILE = 'setup.lock';

    /** @var Closure(string, array<string,string>=): ?array{status:int, head:string} */
    private readonly Closure $fetch;

    /** @var array<string, array{status:int, head:string}|null> answers from healthz per address */
    private array $healthAnswers = [];

    /** @var array<string, string> results of dataFolderExposure per address (run() discards them) */
    private array $exposureAnswers = [];

    /**
     * @param (callable(string): ?array{status:int, head:string})|null $fetch fetcher for the self-checks
     *        (SetupHandlers gives SelfFetch::forRequest); without a fetcher every check is "unclear"
     */
    public function __construct(private readonly Paths $paths, ?callable $fetch = null)
    {
        $this->fetch = $fetch === null ? static fn(string $url): ?array => null : Closure::fromCallable($fetch);
    }

    /**
     * true as long as there is no database or no account. Creates nothing. Throws if more than one
     * database lies in the data folder (Paths::databaseFile); then setup stays closed.
     */
    public static function needed(Paths $paths): bool
    {
        $file = $paths->databaseFile();
        if ($file === null) {
            return true;
        }
        $db = Database::open($file);
        try {
            $pdo = $db->pdo();
            $table = $pdo->query("select 1 from sqlite_master where type = 'table' and name = 'users'")->fetchColumn();
            if ($table === false) {
                return true; // file without tables, for example from an aborted attempt
            }
            return $pdo->query('select 1 from users limit 1')->fetchColumn() === false;
        } finally {
            $db->close();
        }
    }

    /**
     * Creates the database with a new random name (a database from an aborted attempt is renamed for that), brings
     * it up to date, stores the proxy switch and the public address and creates the admin account last (that is the
     * block: from then on needed() is false). An invalid $publicUrl (such as http) is not stored, the
     * address is then recognized on every request. Everything runs under one file lock, so two concurrent
     * calls never set up two accounts. Setup does not touch sending mail: after the first
     * login the admin lands on "Set up sending mail" (Email\Duty).
     *
     * @throws SetupClosed if an account already exists
     * @throws \Tokenlore\Auth\AuthError on an invalid name or password (setup then stays open)
     */
    public function run(string $username, string $pw, ?string $publicUrl = null, bool $trustProxy = false): void
    {
        $lockPath = $this->paths->dataDir() . '/' . self::LOCK_FILE;
        $lock = @fopen($lockPath, 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot use the lock file in the data folder.');
        }
        // After completion the confirmation checks the data folder afresh.
        $this->exposureAnswers = [];
        try {
            if (!self::needed($this->paths)) {
                throw new SetupClosed();
            }
            $db = Database::open($this->freshDatabaseFile());
            try {
                (new Migrator($db, $this->paths))->migrate();
                $changes = ['trust_proxy' => $trustProxy];
                if ($publicUrl !== null && ServerSettings::validPublicUrl($publicUrl)) {
                    $changes['public_url'] = $publicUrl;
                }
                ServerSettings::load($db)->save($changes);
                (new Users($db))->create($username, $pw, 'admin');
            } finally {
                $db->close();
            }
            ProofFile::remove($this->proofPath());
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * The code the proof file must contain, derived from the form token of the visitor (cookie).
     * Whoever reads the file cannot use the code for a token of their own.
     */
    public static function proofCode(string $token): string
    {
        return substr(hash('sha256', 'tokenlore-setup-proof:' . $token), 0, 32);
    }

    /** Is the proof file with the code for $token in the data folder (see ProofFile)? */
    public function proofPresent(string $token, ?int $now = null): bool
    {
        return ProofFile::matches($this->proofPath(), self::proofCode($token), $now ?? time(), self::PROOF_TTL);
    }

    private function proofPath(): string
    {
        return $this->paths->dataDir() . '/' . self::PROOF_FILE;
    }

    /**
     * Does <base>/<file> answer with the database file? true: yes (200 or 206 with the start of a SQLite file);
     * false: no (blocked, not found, redirected or another page instead of the file, such as the
     * catch-all response of a server); null: unclear (no fetch possible, server error).
     *
     * @param string $file path relative to the base address, e.g. data/probe-<random>.sqlite. Never the name of the real
     *        database: the base address comes from the host header of the visitor.
     */
    public function reachability(string $baseUrl, string $file): ?bool
    {
        $answer = ($this->fetch)(rtrim($baseUrl, '/') . '/' . ltrim($file, '/'));
        if ($answer === null || $answer['status'] >= 500) {
            return null;
        }
        return in_array($answer['status'], [200, 206], true) && str_starts_with($answer['head'], self::SQLITE_MAGIC);
    }

    /** true only on a sure hit: the database file is reachable from outside (see reachability). */
    public function databaseReachable(string $baseUrl, string $file): bool
    {
        return $this->reachability($baseUrl, $file) === true;
    }

    /**
     * Does a fetch of <base>/api/healthz reach the application (so do the rewrite rules work)? Before
     * setup it answers there with 503 and NOT_READY; any other answer (404 of the web server, a
     * catch-all page) means: no. null: unclear (no fetch possible).
     */
    public function rewriteWorks(string $baseUrl): ?bool
    {
        $answer = $this->health(rtrim($baseUrl, '/') . '/api/healthz');
        if ($answer === null) {
            return null;
        }
        return self::isAppAnswer($answer);
    }

    /**
     * Does the Authorization header (the device key of the plugins) reach PHP? With Apache and CGI/FastCGI
     * it is lost without the rules of the .htaccess. The application itself is asked: its healthz before
     * setup reports whether the header sent along (Bearer tl_probe) arrived. With $rewrite === true the
     * answer from rewriteWorks() serves, otherwise the fetch goes through index.php. null: unclear (no fetch
     * possible, or the application did not answer).
     *
     * @param ?bool $rewrite result of rewriteWorks() for the same address
     */
    public function authorizationArrives(string $baseUrl, ?bool $rewrite): ?bool
    {
        if ($rewrite === null) {
            return null;
        }
        $url = rtrim($baseUrl, '/') . ($rewrite ? '/api/healthz' : '/index.php/api/healthz');
        $answer = $this->health($url);
        if ($answer === null || !self::isAppAnswer($answer)) {
            return null;
        }
        $data = json_decode($answer['head'], true);
        return is_array($data) && is_bool($data['authorization'] ?? null) ? $data['authorization'] : null;
    }

    /**
     * Fetch of healthz with the probe header; the answer per address is remembered (rewriteWorks and
     * authorizationArrives thus only ask once).
     *
     * @return array{status:int, head:string}|null
     */
    private function health(string $url): ?array
    {
        if (!array_key_exists($url, $this->healthAnswers)) {
            $this->healthAnswers[$url] = ($this->fetch)($url, ['Authorization' => self::PROBE_AUTHORIZATION]);
        }
        return $this->healthAnswers[$url];
    }

    /** @param array{status:int, head:string} $answer */
    private static function isAppAnswer(array $answer): bool
    {
        return $answer['status'] === 503 && str_contains($answer['head'], self::NOT_READY);
    }

    /**
     * Checks whether the data folder is reachable through the web address, with a throwaway probe file (probe-<32 hex>.sqlite,
     * the SQLite start plus randomness), which is deleted afterwards in any case. The name of the real database never
     * goes into a fetch. If the data folder lies outside the installation folder, it is not reachable through the address of
     * the server: OUTSIDE, no fetch. The result per address is remembered (until run()), so one request
     * writes and fetches at most one probe file.
     *
     * @return self::EXPOSED|self::SAFE|self::UNKNOWN|self::OUTSIDE
     */
    public function dataFolderExposure(string $baseUrl): string
    {
        return $this->exposureAnswers[$baseUrl] ??= $this->probeDataFolder($baseUrl);
    }

    /** @return self::EXPOSED|self::SAFE|self::UNKNOWN|self::OUTSIDE */
    private function probeDataFolder(string $baseUrl): string
    {
        $urlPath = $this->dataUrlPath();
        if ($urlPath === null) {
            return self::OUTSIDE;
        }
        // Never with the name of the real database: the base address comes from the host header of the visitor, who
        // could otherwise steer it to a host of their own and learn the secret file name.
        $name = 'probe-' . bin2hex(random_bytes(16)) . '.sqlite';
        $probe = $this->paths->dataDir() . '/' . $name;
        try {
            if (file_put_contents($probe, self::SQLITE_MAGIC . random_bytes(48)) === false) {
                return self::UNKNOWN;
            }
            return self::label($this->reachability($baseUrl, $urlPath . '/' . $name));
        } catch (\Throwable) {
            return self::UNKNOWN;
        } finally {
            if (is_file($probe)) {
                @unlink($probe);
            }
        }
    }

    /**
     * Path for the database of this setup: always a new random name. A database from an
     * aborted attempt (without an account) is renamed for that, together with the WAL and SHM file; this way no name
     * remains that could have stood somewhere before.
     */
    private function freshDatabaseFile(): string
    {
        $fresh = $this->paths->newDatabaseFile();
        $orphan = $this->paths->databaseFile();
        if ($orphan !== null) {
            foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
                if (is_file($orphan . $suffix) && !rename($orphan . $suffix, $fresh . $suffix)) {
                    throw new RuntimeException('Cannot rename the database from an aborted attempt.');
                }
            }
        }
        return $fresh;
    }

    /**
     * Path of the data folder below the base address (default "data"), each segment encoded; null if the
     * folder does not lie in the installation folder.
     */
    public function dataUrlPath(): ?string
    {
        $install = rtrim(str_replace('\\', '/', $this->paths->installDir()), '/') . '/';
        $data = str_replace('\\', '/', $this->paths->dataDir());
        if (!str_starts_with($data . '/', $install) || $data . '/' === $install) {
            return null;
        }
        $segments = explode('/', trim(substr($data, strlen($install)), '/'));
        if (in_array('..', $segments, true) || in_array('.', $segments, true) || in_array('', $segments, true)) {
            return null;
        }
        return implode('/', array_map('rawurlencode', $segments));
    }

    /**
     * Does the visitor suggest a proxy? Yes, if the request carries X-Forwarded-For and comes from a
     * local or private address: typically nginx in front of Apache (Plesk). A stranger from outside
     * does not count, even if they set the header themselves.
     */
    public static function proxySuggested(Request $r): bool
    {
        $forwarded = trim($r->header('x-forwarded-for') ?? '');
        $remote = trim($r->remoteAddr);
        if ($forwarded === '' || filter_var(explode('%', $remote, 2)[0], FILTER_VALIDATE_IP) === false) {
            return false;
        }
        return !Network::isPublicAddress($remote);
    }

    private static function label(?bool $reachable): string
    {
        return $reachable === null ? self::UNKNOWN : ($reachable ? self::EXPOSED : self::SAFE);
    }
}
