<?php

declare(strict_types=1);

namespace Tokenlore\Mail;

// One delivery path: SMTP (SmtpTransport) or the PHP function mail() (PhpMailTransport). Tests set their own
// (Mailer takes a factory), so they can inspect mails or fake errors.
interface Transport
{
    /** @throws MailError when the mail was not accepted */
    public function send(Message $message): void;

    /**
     * Checks without sending whether it would work: for SMTP, connection, encryption and login; for mail(), whether the
     * function exists.
     *
     * @throws MailError
     */
    public function verify(): void;
}
