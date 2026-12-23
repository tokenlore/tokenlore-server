<?php

declare(strict_types=1);

namespace Tokenlore\Team;

use Tokenlore\Mail\MailConfigError;
use Tokenlore\Mail\MailError;
use Tokenlore\Mail\Mailer;
use Tokenlore\Mail\MailText;

// Inviting by mail: creates the invitation (Links) and sends the link in the chosen language to the invited
// address (success criterion 9). Sending runs in the admin's request, so they see an error right away.
//
// If sending a new invitation fails, it does not exist (otherwise an invitation would stand in the list whose link
// nobody has). If it fails on "Send again", the old link is no longer valid all the same; the invitation stays open,
// and the admin sends again.
final class Invitations
{
    public function __construct(private readonly Links $links, private readonly Mailer $mailer)
    {
    }

    /**
     * Invites $email in the language $lang and sends the link. Errors like Links::invite, plus MailConfigError and
     * MailError (then there is no invitation).
     *
     * @param string $server public address of the server (Config\BaseUrl::effective)
     * @return array{id:int,email:string,lang:string,expires_at:int}
     */
    public function invite(int $by, string $email, string $lang, string $server): array
    {
        $link = $this->links->invite($by, $email, $lang);
        try {
            $this->send($link, $server);
        } catch (MailConfigError|MailError $e) {
            $this->links->discard($link['id'], $link['token']);
            throw $e;
        }
        return self::withoutToken($link);
    }

    /**
     * "Send again": new link for the invitation $id in its language. Errors like Links::renew, plus MailConfigError
     * and MailError.
     *
     * @return array{id:int,email:string,lang:string,expires_at:int}
     */
    public function resend(int $by, int $id, string $server): array
    {
        $link = $this->links->renew($by, $id);
        $this->send($link, $server);
        return self::withoutToken($link);
    }

    /**
     * The link of the redemption page: start page of the website plus hash route #/link/<token>. If the address ends on
     * /index.php (rewrite rules do not work), that is the start page; otherwise the address with a slash.
     */
    public static function url(string $server, string $token): string
    {
        $base = rtrim($server, '/');
        return (str_ends_with($base, '/index.php') ? $base : $base . '/') . '#/link/' . $token;
    }

    /** @param array{id:int,email:string,lang:string,token:string,expires_at:int} $link */
    private function send(array $link, string $server): void
    {
        $lang = $link['lang'];
        $this->mailer->send($link['email'], MailText::get($lang, 'invite.subject'), MailText::get($lang, 'invite.body', [
            'link' => self::url($server, $link['token']),
            'server' => $server,
            'days' => intdiv(Links::INVITE_TTL, 86400),
        ]));
    }

    /**
     * Without token: that is only in the mail.
     *
     * @param array{id:int,email:string,lang:string,token:string,expires_at:int} $link
     * @return array{id:int,email:string,lang:string,expires_at:int}
     */
    private static function withoutToken(array $link): array
    {
        unset($link['token']);
        return $link;
    }
}
