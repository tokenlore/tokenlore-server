<?php

declare(strict_types=1);

namespace Tokenlore\Mail;

use Closure;

// Sending via the PHP function mail(), i.e. via the hoster's mail delivery. Whether the mail arrives, PHP does not
// know: mail() only reports whether the hoster accepted it for forwarding. Checking without sending therefore
// means just this: does the function exist?
final class PhpMailTransport implements Transport
{
    private readonly Closure $mail;
    private readonly Closure $available;

    /**
     * @param (callable(string, string, string, array<string,string>, string): bool)|null $mail substitute for mail() (tests)
     * @param (callable(): bool)|null $available substitute for the check whether mail() is there (tests)
     */
    public function __construct(private readonly MailConfig $config, ?callable $mail = null, ?callable $available = null)
    {
        // Resolve only when called: if mail() is switched off, mail(...) would already fail here.
        $this->mail = $mail === null
            ? static fn(string $to, string $subject, string $body, array $headers, string $params): bool => mail($to, $subject, $body, $headers, $params)
            : Closure::fromCallable($mail);
        // function_exists is false for functions from disable_functions (PHP 8).
        $this->available = $available === null ? static fn(): bool => function_exists('mail') : Closure::fromCallable($available);
    }

    public function verify(): void
    {
        if (!($this->available)()) {
            throw new MailError(MailError::UNAVAILABLE, 'The PHP function mail() is disabled on this server.');
        }
    }

    public function send(Message $message): void
    {
        $this->verify();
        $headers = $message->headers();
        // mail() sets To and Subject itself from the arguments.
        $to = $headers['To'];
        $subject = $headers['Subject'];
        unset($headers['To'], $headers['Subject']);
        // The envelope sender (-f) is the return address: many hosters require it, otherwise the web server's name
        // applies, and messages about undeliverable mails would go nowhere. Only for an address without characters
        // that mean something to sendmail's command line (PHP escapes those as well).
        $params = preg_match('/^[A-Za-z0-9._+\-]+@[A-Za-z0-9.\-]+\z/', $message->bounceTo) === 1 ? '-f' . $message->bounceTo : '';
        $warnings = [];
        set_error_handler(static function (int $severity, string $text) use (&$warnings): bool {
            $warnings[] = $text;
            return true;
        });
        try {
            $ok = ($this->mail)($to, $subject, $message->encodedBody(), $headers, $params);
        } catch (\Throwable $e) {
            $warnings[] = $e->getMessage();
            $ok = false;
        } finally {
            restore_error_handler();
        }
        if ($ok !== true) {
            $detail = $warnings === [] ? 'mail() returned false.' : (string) end($warnings);
            throw new MailError(MailError::FAILED, $this->config->redact($detail));
        }
    }
}
