<?php

declare(strict_types=1);

namespace Tokenlore\Mail;

use Closure;
use Tokenlore\Config\Paths;
use Tokenlore\Db\Database;
use Tokenlore\Util\Time;

// The server's mail sending: reads mail.local.php only when mail is needed (once per instance, i.e. per
// request), checks the settings with the mail server, sends, and stores two things in server_settings:
//
// - mail_verified: the check value (MailConfig::fingerprint) of the settings the check last worked with. If it
//   matches the settings in the file, sending counts as set up (READY). Never the password itself.
// - mail_error: the last failed send (kind, response without credentials, time), until another mail goes out. A
//   successful check does not clear it: it sends nothing.
//
// The delivery path comes from a swappable factory (default: SMTP or mail() as the file says); tests set their
// own and can so inspect every mail.
final class Mailer
{
    public const VERIFIED_KEY = 'mail_verified';
    public const ERROR_KEY = 'mail_error';

    /** No mail.local.php file. */
    public const MISSING = 'missing';
    /** The file has an error (MailConfigError). */
    public const INVALID = 'invalid';
    /** The file is valid, but not yet checked successfully with exactly these settings. */
    public const UNVERIFIED = 'unverified';
    /** Set up: valid and checked with exactly these settings. */
    public const READY = 'ready';

    private readonly Closure $transports;
    private readonly Closure $clock;
    private readonly ?Closure $canFinishEarly;
    private MailConfig|MailConfigError|null $loaded = null;

    /**
     * @param Database|null $db without a database (before setup) the mailer stores nothing
     * @param (callable(MailConfig): Transport)|null $transports factory for the delivery path (default: transportFor)
     * @param (callable(): int)|null $clock Unix seconds (default: time())
     * @param (callable(): bool)|null $canFinishEarly can PHP finish the request before sending? Decides whether
     *        transport 'mail' is valid (MailFile::load; default: Http\AfterResponse::canFinishEarly)
     */
    public function __construct(
        private readonly Paths $paths,
        private readonly ?Database $db,
        ?callable $transports = null,
        ?callable $clock = null,
        ?callable $canFinishEarly = null,
    ) {
        $this->transports = $transports === null ? self::transportFor(...) : Closure::fromCallable($transports);
        $this->clock = $clock === null ? time(...) : Closure::fromCallable($clock);
        $this->canFinishEarly = $canFinishEarly === null ? null : Closure::fromCallable($canFinishEarly);
    }

    /** The delivery path for the settings: SMTP or mail(). */
    public static function transportFor(MailConfig $config): Transport
    {
        return $config->transport === MailConfig::SMTP ? new SmtpTransport($config) : new PhpMailTransport($config);
    }

    /**
     * Factory like transportFor, but SMTP with the time limit $seconds for the whole operation: for mails after the
     * response without finishing early (Http\AfterResponse::MAIL_SECONDS). mail() has no limit of its own; without
     * finishing early MailFile::load does not allow it at all, so the mail() branch does not apply here.
     *
     * @return Closure(MailConfig): Transport
     */
    public static function transportsWithin(float $seconds): Closure
    {
        return static fn(MailConfig $config): Transport => $config->transport === MailConfig::SMTP
            ? new SmtpTransport($config, $seconds)
            : new PhpMailTransport($config);
    }

    /**
     * The settings from mail.local.php (read on the first call).
     *
     * @throws MailConfigError
     */
    public function config(): MailConfig
    {
        if ($this->loaded === null) {
            try {
                $this->loaded = MailFile::load($this->paths, $this->canFinishEarly);
            } catch (MailConfigError $e) {
                $this->loaded = $e;
            }
        }
        if ($this->loaded instanceof MailConfigError) {
            throw $this->loaded;
        }
        return $this->loaded;
    }

    /** @return self::MISSING|self::INVALID|self::UNVERIFIED|self::READY */
    public function state(): string
    {
        try {
            $config = $this->config();
        } catch (MailConfigError $e) {
            return $e->reason === MailConfigError::MISSING ? self::MISSING : self::INVALID;
        }
        $stored = $this->setting(self::VERIFIED_KEY);
        return $stored !== null && $config->matchesFingerprint($stored) ? self::READY : self::UNVERIFIED;
    }

    public function configured(): bool
    {
        return $this->state() === self::READY;
    }

    /**
     * Checks the settings with the mail server without sending anything, and on success stores their check value
     * (with database). Returns the check value: setup stores it in the new database itself.
     *
     * @throws MailConfigError when the file is missing or has an error
     * @throws MailError when the check fails
     */
    public function verify(): string
    {
        $config = $this->config();
        ($this->transports)($config)->verify();
        $fingerprint = $config->fingerprint();
        if ($this->db !== null) {
            self::storeVerified($this->db, $fingerprint);
        }
        return $fingerprint;
    }

    /** Stores the check value of settings that worked (also used by setup for its new database). */
    public static function storeVerified(Database $db, string $fingerprint): void
    {
        self::put($db, self::VERIFIED_KEY, $fingerprint);
    }

    /**
     * Sends a mail from the sender in the file, with bounce_to as the envelope return address. A failed send is remembered (lastError), a
     * successful one clears the remembered error.
     *
     * @throws MailConfigError when the file is missing or has an error (not remembered: state() shows it)
     * @throws MailError when the send fails
     * @throws \InvalidArgumentException on an invalid address or invalid subject (programming error or input)
     */
    public function send(string $to, string $subject, string $text): void
    {
        $config = $this->config();
        $now = ($this->clock)();
        $message = Message::create($config->from, $to, $subject, $text, $now, $config->bounceTo);
        try {
            ($this->transports)($config)->send($message);
        } catch (MailError $e) {
            if ($this->db !== null) {
                self::put($this->db, self::ERROR_KEY, json_encode(['kind' => $e->kind, 'detail' => $e->detail, 'at' => $now],
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
            throw $e;
        }
        if ($this->db !== null) {
            $this->db->pdo()->prepare('delete from server_settings where key = ?')->execute([self::ERROR_KEY]);
        }
    }

    /** @return array{kind:string, detail:string, at:string}|null the last failed send, at as RFC 3339 */
    public function lastError(): ?array
    {
        $raw = $this->setting(self::ERROR_KEY);
        $data = $raw === null ? null : json_decode($raw, true);
        if (!is_array($data) || !is_string($data['kind'] ?? null) || !is_string($data['detail'] ?? null) || !is_int($data['at'] ?? null)) {
            return null;
        }
        return ['kind' => $data['kind'], 'detail' => $data['detail'], 'at' => Time::isoSec($data['at'])];
    }

    /**
     * Status for the server settings: state, what is wrong (problem), the visible settings (never the user
     * name or password) and the last failed send.
     *
     * @return array<string,mixed>
     */
    public function status(): array
    {
        $state = $this->state();
        $problem = null;
        $summary = ['transport' => null, 'host' => null, 'port' => null, 'encryption' => null, 'from' => null, 'bounce_to' => null];
        try {
            $summary = $this->config()->summary();
        } catch (MailConfigError $e) {
            $problem = $e->toArray();
        }
        return ['state' => $state, 'problem' => $problem] + $summary + ['last_error' => $this->lastError()];
    }

    private function setting(string $key): ?string
    {
        if ($this->db === null) {
            return null;
        }
        $st = $this->db->pdo()->prepare('select value from server_settings where key = ?');
        $st->execute([$key]);
        $value = $st->fetchColumn();
        return $value === false ? null : (string) $value;
    }

    private static function put(Database $db, string $key, string $value): void
    {
        $db->pdo()->prepare('insert into server_settings (key, value) values (?, ?) on conflict(key) do update set value = excluded.value')
            ->execute([$key, $value]);
    }
}
