<?php

declare(strict_types=1);

namespace Tokenlore\Mail;

use Closure;

// Versand über die PHP-Funktion mail(), also über den Mailversand des Hosters. Ob die Mail ankommt, weiß PHP nicht:
// mail() meldet nur, ob der Hoster sie zur Weitergabe angenommen hat. Prüfen ohne Versand heißt hier deshalb nur:
// Gibt es die Funktion?
final class PhpMailTransport implements Transport
{
    private readonly Closure $mail;
    private readonly Closure $available;

    /**
     * @param (callable(string, string, string, array<string,string>, string): bool)|null $mail Ersatz für mail() (Tests)
     * @param (callable(): bool)|null $available Ersatz für die Prüfung, ob mail() da ist (Tests)
     */
    public function __construct(private readonly MailConfig $config, ?callable $mail = null, ?callable $available = null)
    {
        // Erst beim Aufruf auflösen: Ist mail() abgeschaltet, scheiterte schon mail(...) hier.
        $this->mail = $mail === null
            ? static fn(string $to, string $subject, string $body, array $headers, string $params): bool => mail($to, $subject, $body, $headers, $params)
            : Closure::fromCallable($mail);
        // function_exists ist für Funktionen aus disable_functions false (PHP 8).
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
        // To und Subject setzt mail() selbst aus den Argumenten.
        $to = $headers['To'];
        $subject = $headers['Subject'];
        unset($headers['To'], $headers['Subject']);
        // Absender des Umschlags (-f) ist die Rücksendeadresse: Viele Hoster verlangen ihn, sonst gilt der Name des
        // Webservers, und Meldungen über nicht zustellbare Mails gingen ins Leere. Nur bei einer Adresse ohne Zeichen,
        // die für die Kommandozeile von sendmail etwas bedeuten (PHP maskiert zusätzlich).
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
