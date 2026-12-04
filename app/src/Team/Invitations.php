<?php

declare(strict_types=1);

namespace Tokenlore\Team;

use Tokenlore\Mail\MailConfigError;
use Tokenlore\Mail\MailError;
use Tokenlore\Mail\Mailer;
use Tokenlore\Mail\MailText;

// Einladen per Mail: legt die Einladung an (Links) und verschickt den Link in der gewählten Sprache an die eingeladene
// Adresse (Erfolgssatz 9). Der Versand läuft in der Anfrage des Admins, damit er einen Fehler gleich sieht.
//
// Scheitert der Versand einer neuen Einladung, gibt es sie nicht (sonst stünde eine Einladung in der Liste, deren Link
// niemand hat). Scheitert er bei „Erneut senden“, gilt der alte Link trotzdem nicht mehr; die Einladung bleibt offen,
// und der Admin sendet erneut.
final class Invitations
{
    public function __construct(private readonly Links $links, private readonly Mailer $mailer)
    {
    }

    /**
     * Lädt $email in der Sprache $lang ein und schickt den Link. Fehler wie Links::invite, dazu MailConfigError und
     * MailError (dann gibt es keine Einladung).
     *
     * @param string $server öffentliche Adresse des Servers (Config\BaseUrl::effective)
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
     * „Erneut senden“: neuer Link für die Einladung $id in ihrer Sprache. Fehler wie Links::renew, dazu MailConfigError
     * und MailError.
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
     * Der Link der Einlöseseite: Startseite der Webseite plus Hash-Route #/link/<token>. Endet die Adresse auf
     * /index.php (Umschreibregeln wirken nicht), ist das die Startseite; sonst die Adresse mit Schrägstrich.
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
     * Ohne Token: Das steht nur in der Mail.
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
