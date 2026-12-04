<?php

declare(strict_types=1);

namespace Tokenlore\Email;

use Tokenlore\Mail\Mailer;

// Die Pflicht vor allem anderen auf der Webseite: erst muss der Mailversand eingerichtet sein (MAIL), dann braucht jedes
// Konto eine bestätigte Adresse (EMAIL). Solange eine greift, beantwortet der Server Endpunkte mit Sitzung mit 403 und
// dem Code der Pflicht (Http\Middleware::requireSession), außer denen, die sie ausdrücklich zulassen (/api/me, Abmelden,
// die Endpunkte der Pflicht-Seiten). Plugin, Koppeln mit fertigem Code und Anmelden laufen ohne Sitzung und sind nie
// betroffen.
//
// Der Stand des Mailversands wird einmal je Anfrage ermittelt (Mailer liest mail.local.php beim ersten Bedarf).
final class Duty
{
    /** Der Admin muss den Mailversand einrichten (Code der 403-Antwort). */
    public const MAIL = 'mail_setup_required';
    /** Das Konto braucht eine bestätigte Adresse (Code der 403-Antwort). */
    public const EMAIL = 'email_required';

    private ?bool $mailReady = null;

    public function __construct(private readonly Mailer $mailer, private readonly Addresses $addresses)
    {
    }

    /** Ist der Mailversand eingerichtet (gültige Datei, mit genau diesen Angaben geprüft)? */
    public function mailReady(): bool
    {
        return $this->mailReady ??= $this->mailer->configured();
    }

    /** @return array{kind:string, detail:string, at:string}|null der letzte gescheiterte Versand (Mail\Mailer::lastError) */
    public function mailError(): ?array
    {
        return $this->mailer->lastError();
    }

    /** @return self::MAIL|self::EMAIL|null die Pflicht, die für das Konto $uid gerade greift */
    public function of(int $uid): ?string
    {
        if (!$this->mailReady()) {
            return self::MAIL;
        }
        return $this->addresses->confirmed($uid) === null ? self::EMAIL : null;
    }
}
