<?php

declare(strict_types=1);

namespace Tokenlore\Email;

use Tokenlore\Mail\Mailer;

// The duty that comes before everything else on the website: first the mail sending must be set up (MAIL), then every
// account needs a confirmed address (EMAIL). As long as one applies, the server answers endpoints with a session with 403 and
// the code of the duty (Http\Middleware::requireSession), except those that expressly allow it (/api/me, sign-out,
// the endpoints of the duty pages). Plugin, pairing with an already generated code and sign-in run without a session and are never
// affected.
//
// The state of mail sending is determined once per request (Mailer reads mail.local.php at the first need).
final class Duty
{
    /** The admin must set up mail sending (code of the 403 response). */
    public const MAIL = 'mail_setup_required';
    /** The account needs a confirmed address (code of the 403 response). */
    public const EMAIL = 'email_required';

    private ?bool $mailReady = null;

    public function __construct(private readonly Mailer $mailer, private readonly Addresses $addresses)
    {
    }

    /** Is mail sending set up (valid file, checked with exactly these details)? */
    public function mailReady(): bool
    {
        return $this->mailReady ??= $this->mailer->configured();
    }

    /** @return array{kind:string, detail:string, at:string}|null the last failed sending (Mail\Mailer::lastError) */
    public function mailError(): ?array
    {
        return $this->mailer->lastError();
    }

    /** @return self::MAIL|self::EMAIL|null the duty that currently applies for the account $uid */
    public function of(int $uid): ?string
    {
        if (!$this->mailReady()) {
            return self::MAIL;
        }
        return $this->addresses->confirmed($uid) === null ? self::EMAIL : null;
    }
}
