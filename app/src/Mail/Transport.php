<?php

declare(strict_types=1);

namespace Tokenlore\Mail;

// Ein Versandweg: SMTP (SmtpTransport) oder die PHP-Funktion mail() (PhpMailTransport). Tests setzen einen eigenen
// ein (Mailer nimmt eine Fabrik), damit sie Mails mitlesen oder Fehler vortäuschen können.
interface Transport
{
    /** @throws MailError wenn die Mail nicht angenommen wurde */
    public function send(Message $message): void;

    /**
     * Prüft ohne Versand, ob es klappen würde: bei SMTP Verbindung, Verschlüsselung und Anmeldung, bei mail(), ob es
     * die Funktion gibt.
     *
     * @throws MailError
     */
    public function verify(): void;
}
