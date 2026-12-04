<?php

declare(strict_types=1);

namespace Tokenlore\Mail;

// Texte der Mails je Sprache (de, en) mit denselben Schlüsseln (ein Test prüft das). Reiner Text, kein HTML;
// {name} steht für einen Wert. Die Sprache kommt von der Seite, die die Mail auslöst. Schlüssel auf _no_server: dieselbe
// Mail ohne Serveradresse, für Mails, die eine Anfrage ohne Anmeldung auslöst, wenn keine öffentliche Adresse gespeichert
// ist (die Adresse aus dem Host-Kopf könnte ein Fremder bestimmen). Ändert sich ein Text, die Fassung daneben mitziehen.
final class MailText
{
    public const LANGS = ['de', 'en'];

    private const DE = [
        'test.subject' => 'Testmail von tokenlore',
        'test.body' => "Hallo,\n\ndiese Mail hat dein tokenlore-Server unter {server} geschickt, weil du unter Einstellungen → Server „Testmail senden“ gewählt hast.\n\nKommt sie an, funktioniert der Mailversand.\n\nDein tokenlore-Server",
        'confirm.subject' => 'Dein Code für tokenlore: E-Mail-Adresse bestätigen',
        'confirm.body' => "Hallo,\n\nmit diesem Code bestätigst du deine E-Mail-Adresse bei tokenlore unter {server}:\n\n    {code}\n\nTipp ihn auf der Seite ein, auf der du die Adresse eingegeben hast. Er gilt {minutes} Minuten.\n\nHast du keine Adresse eingegeben, kannst du diese Mail einfach löschen.\n\nDein tokenlore-Server",
        'changed.subject' => 'Deine Adresse bei tokenlore wurde geändert',
        'changed.body' => "Hallo,\n\nfür dein Konto bei tokenlore unter {server} gilt ab jetzt eine andere E-Mail-Adresse. Mails von tokenlore gehen nicht mehr an diese Adresse.\n\nWarst du das nicht, sag bitte sofort deinem Admin Bescheid.\n\nDein tokenlore-Server",
        'changed_by_admin.body' => "Hallo,\n\nder Admin von tokenlore unter {server} hat für dein Konto eine andere E-Mail-Adresse eingetragen. Mails von tokenlore gehen nicht mehr an diese Adresse.\n\nWusstest du davon nichts, sprich bitte deinen Admin an.\n\nDein tokenlore-Server",
        'invite.subject' => 'Einladung zu tokenlore',
        'invite.body' => "Hallo,\n\ndu bist zu tokenlore unter {server} eingeladen. So richtest du alles ein:\n\n1. Öffne diesen Link und wähle deinen Benutzernamen und ein Passwort:\n\n    {link}\n\n   Der Link gilt {days} Tage und lässt sich nur einmal benutzen.\n\n2. Installiere das Plugin in Claude Code mit diesen zwei Befehlen:\n\n    /plugin marketplace add tokenlore/tokenlore\n    /plugin install tokenlore@tokenlore\n\n3. Öffne in tokenlore „Gerät hinzufügen“ und folge den Schritten dort.\n\nHast du keine Einladung erwartet, kannst du diese Mail einfach löschen.\n\nDein tokenlore-Server",
        'reset.subject' => 'Dein Code für tokenlore: Passwort zurücksetzen',
        'reset.body' => "Hallo,\n\nmit diesem Code setzt du dein Passwort bei tokenlore unter {server} neu:\n\n    {code}\n\nTipp ihn auf der Anmeldeseite ein, auf der du „Passwort vergessen?“ gewählt hast. Er gilt {minutes} Minuten.\n\nHast du nichts angefordert, kannst du diese Mail einfach löschen; dein Passwort bleibt, wie es ist.\n\nDein tokenlore-Server",
        'reset.body_no_server' => "Hallo,\n\nmit diesem Code setzt du dein Passwort bei tokenlore neu:\n\n    {code}\n\nTipp ihn auf der Anmeldeseite ein, auf der du „Passwort vergessen?“ gewählt hast. Er gilt {minutes} Minuten.\n\nHast du nichts angefordert, kannst du diese Mail einfach löschen; dein Passwort bleibt, wie es ist.\n\nDein tokenlore-Server",
        'password_changed.subject' => 'Dein Passwort bei tokenlore wurde geändert',
        'password_changed.body' => "Hallo,\n\ndas Passwort deines Kontos bei tokenlore unter {server} wurde gerade mit einem Code aus einer Mail neu gesetzt. Alle anderen Anmeldungen sind damit beendet.\n\nWarst du das nicht, sag bitte sofort deinem Admin Bescheid.\n\nDein tokenlore-Server",
        'password_changed.body_no_server' => "Hallo,\n\ndas Passwort deines Kontos bei tokenlore wurde gerade mit einem Code aus einer Mail neu gesetzt. Alle anderen Anmeldungen sind damit beendet.\n\nWarst du das nicht, sag bitte sofort deinem Admin Bescheid.\n\nDein tokenlore-Server",
    ];

    private const EN = [
        'test.subject' => 'Test mail from tokenlore',
        'test.body' => "Hello,\n\nyour tokenlore server at {server} sent this mail because you chose “Send test mail” under Settings → Server.\n\nIf it arrives, sending mail works.\n\nYour tokenlore server",
        'confirm.subject' => 'Your tokenlore code: confirm your email address',
        'confirm.body' => "Hello,\n\nuse this code to confirm your email address with tokenlore at {server}:\n\n    {code}\n\nEnter it on the page where you entered the address. It is valid for {minutes} minutes.\n\nIf you did not enter an address, you can simply delete this mail.\n\nYour tokenlore server",
        'changed.subject' => 'Your tokenlore address was changed',
        'changed.body' => "Hello,\n\nyour tokenlore account at {server} now uses a different email address. Mail from tokenlore no longer goes to this address.\n\nIf this was not you, please tell your admin right away.\n\nYour tokenlore server",
        'changed_by_admin.body' => "Hello,\n\nthe admin of tokenlore at {server} entered a different email address for your account. Mail from tokenlore no longer goes to this address.\n\nIf you did not know about this, please talk to your admin.\n\nYour tokenlore server",
        'invite.subject' => 'Invitation to tokenlore',
        'invite.body' => "Hello,\n\nyou are invited to tokenlore at {server}. Here is how to set everything up:\n\n1. Open this link and choose your username and a password:\n\n    {link}\n\n   The link is valid for {days} days and works only once.\n\n2. Install the plugin in Claude Code with these two commands:\n\n    /plugin marketplace add tokenlore/tokenlore\n    /plugin install tokenlore@tokenlore\n\n3. In tokenlore, open “Add a device” and follow the steps there.\n\nIf you did not expect an invitation, you can simply delete this mail.\n\nYour tokenlore server",
        'reset.subject' => 'Your tokenlore code: reset your password',
        'reset.body' => "Hello,\n\nuse this code to set a new password for tokenlore at {server}:\n\n    {code}\n\nEnter it on the sign-in page where you chose “Forgot your password?”. It is valid for {minutes} minutes.\n\nIf you did not ask for it, you can simply delete this mail; your password stays as it is.\n\nYour tokenlore server",
        'reset.body_no_server' => "Hello,\n\nuse this code to set a new password for tokenlore:\n\n    {code}\n\nEnter it on the sign-in page where you chose “Forgot your password?”. It is valid for {minutes} minutes.\n\nIf you did not ask for it, you can simply delete this mail; your password stays as it is.\n\nYour tokenlore server",
        'password_changed.subject' => 'Your tokenlore password was changed',
        'password_changed.body' => "Hello,\n\nthe password of your tokenlore account at {server} was just set anew with a code from a mail. All other sign-ins have ended.\n\nIf this was not you, please tell your admin right away.\n\nYour tokenlore server",
        'password_changed.body_no_server' => "Hello,\n\nthe password of your tokenlore account was just set anew with a code from a mail. All other sign-ins have ended.\n\nIf this was not you, please tell your admin right away.\n\nYour tokenlore server",
    ];

    private function __construct()
    {
    }

    /** Text zum Schlüssel, {name} durch $vars[name] ersetzt. Unbekannte Sprache: englisch; unbekannter Schlüssel: LogicException. */
    public static function get(string $lang, string $key, array $vars = []): string
    {
        $table = $lang === 'de' ? self::DE : self::EN;
        if (!isset($table[$key])) {
            throw new \LogicException('Unknown mail text: ' . $key);
        }
        $pairs = [];
        foreach ($vars as $name => $value) {
            $pairs['{' . $name . '}'] = (string) $value;
        }
        return strtr($table[$key], $pairs);
    }

    /** @return list<string> die Schlüssel einer Sprache (für den Test auf gleiche Schlüssel) */
    public static function keys(string $lang): array
    {
        return array_keys($lang === 'de' ? self::DE : self::EN);
    }
}
