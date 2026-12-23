<?php

declare(strict_types=1);

namespace Tokenlore\Http;

// Language and texts of the PHP pages that are not the website: setup (app/templates/setup.php) and old
// database (app/templates/old-database.php), plus the plain-text errors from ErrorCode::text.
//
// Language: ?lang=de|en overrides the cookie tl_lang, the cookie overrides Accept-Language (German, if German
// is preferred, otherwise English, like the website). A valid ?lang sets the cookie (finish), so that reloading and the
// POST of the form keep the choice; an invalid value does not count.
//
// Texts: one table per language with the same keys (a test checks that). {name} stands for a value.
// Keys with req., error. and plain. are plain text (get, escaped on output); all others are fixed HTML (html, values
// inside them are escaped).
final class PageText
{
    public const LANGS = ['de', 'en'];
    public const COOKIE = 'tl_lang';
    private const COOKIE_TTL = 31536000;

    /** The language of the request: de or en. */
    public static function lang(Request $r): string
    {
        $query = $r->query['lang'] ?? null;
        if (is_string($query) && in_array($query, self::LANGS, true)) {
            return $query;
        }
        $cookie = $r->cookie(self::COOKIE);
        if ($cookie !== null && in_array($cookie, self::LANGS, true)) {
            return $cookie;
        }
        return ErrorCode::prefersGerman($r->header('accept-language')) ? 'de' : 'en';
    }

    /**
     * Vary for every response whose language depends on the request; plus the cookie for a valid ?lang. For the PHP
     * pages; the website uses renewChoice.
     */
    public static function finish(Request $r, Response $response, bool $https): Response
    {
        return self::withChoice($r, $response, $https, $r->query['lang'] ?? null);
    }

    /**
     * For the start page of the website: sets a valid cookie of the request again with the same value. That replaces an
     * HttpOnly cookie, which JavaScript cannot overwrite; the request does not show whether it is one, hence every
     * time. ?lang does not count here: after the setup it stays in the address of the website and would undo a choice
     * made there on every reload.
     */
    public static function renewChoice(Request $r, Response $response, bool $https): Response
    {
        return self::withChoice($r, $response, $https, $r->cookie(self::COOKIE));
    }

    /**
     * Vary, plus the cookie if $choice is a valid language (only the choice, no identifier; path of the application,
     * SameSite=Lax, Secure on https). Not HttpOnly: the website reads and sets the cookie itself, with the same path and
     * flags (web/src/lib/i18n/cookie.ts), so that all pages show the same language.
     */
    private static function withChoice(Request $r, Response $response, bool $https, mixed $choice): Response
    {
        $response = $response->withHeader('Vary', 'Accept-Language, Cookie');
        if (!is_string($choice) || !in_array($choice, self::LANGS, true)) {
            return $response;
        }
        return $response->withCookie(self::COOKIE, $choice, [
            'path' => self::cookiePath($r),
            'maxAge' => self::COOKIE_TTL,
            'secure' => $https,
            'httpOnly' => false,
            'sameSite' => 'Lax',
        ]);
    }

    /**
     * Path of the application for a cookie. Every cookie with this path takes it from here. A semicolon would end the
     * attribute (Response::withCookie rejects it).
     */
    public static function cookiePath(Request $r): string
    {
        return $r->scriptBase === '' ? '/' : str_replace(';', '%3B', BasePath::of($r));
    }

    /** Plain text: {name} replaced by the value, unescaped. Unknown key: LogicException. */
    public static function get(string $lang, string $key, array $vars = []): string
    {
        return strtr(self::raw($lang, $key), self::vars($vars, false));
    }

    /** HTML: the text from the table unchanged, the values escaped. */
    public static function html(string $lang, string $key, array $vars = []): string
    {
        return strtr(self::raw($lang, $key), self::vars($vars, true));
    }

    public static function has(string $lang, string $key): bool
    {
        return isset(self::table($lang)[$key]);
    }

    /** @return list<string> the keys of a language (for the test on equal keys) */
    public static function keys(string $lang): array
    {
        return array_keys(self::table($lang));
    }

    /** DE/EN switch for the pages; the current language is marked, not linked. */
    public static function switcher(string $lang): string
    {
        $out = '<nav class="lang-switch" aria-label="' . self::html($lang, 'lang.label') . '">';
        foreach (self::LANGS as $l) {
            $name = strtoupper($l);
            $label = $l === 'de' ? 'Deutsch' : 'English';
            $out .= $l === $lang
                ? '<span aria-current="true" title="' . $label . '">' . $name . '</span>'
                : '<a href="?lang=' . $l . '" hreflang="' . $l . '" lang="' . $l . '" title="' . $label . '">' . $name . '</a>';
        }
        return $out . '</nav>';
    }

    private static function raw(string $lang, string $key): string
    {
        $table = self::table($lang);
        if (!isset($table[$key])) {
            throw new \LogicException('Unknown page text: ' . $key);
        }
        return $table[$key];
    }

    /** @return array<string,string> */
    private static function table(string $lang): array
    {
        return match ($lang) {
            'de' => self::DE,
            'en' => self::EN,
            default => throw new \LogicException('Unknown language: ' . $lang),
        };
    }

    /** @return array<string,string> */
    private static function vars(array $vars, bool $escape): array
    {
        $out = [];
        foreach ($vars as $k => $v) {
            $v = (string) $v;
            $out['{' . $k . '}'] = $escape ? htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : $v;
        }
        return $out;
    }

    private const DE = [
        'lang.label' => 'Sprache',
        'badge.ok' => 'In Ordnung',
        'badge.fail' => 'Fehler',
        'badge.warn' => 'Warnung',
        'badge.unclear' => 'Unklar',
        'badge.open' => 'Offen',

        // Setup
        'setup.title.done' => 'Einrichtung abgeschlossen',
        'setup.title.form' => 'tokenlore einrichten',
        'setup.exposed.title' => 'Ernste Warnung: Die Datenbank ist von außen abrufbar',
        'setup.exposed.p1' => 'Der Server hat soeben getestet: Eine Datei aus dem Datenordner lässt sich über das Internet abrufen. In diesem Ordner liegt die Datenbank mit allen Nutzungsdaten und den Passwort-Prüfwerten. Wer den Dateinamen kennt, könnte sie herunterladen. Der Name ist zufällig und schwer zu erraten, trotzdem darf das nicht so bleiben.',
        'setup.exposed.p2' => 'Der Schutz, der mitgeliefert wird (die Datei <code>.htaccess</code> im Ordner <code>data</code>), greift hier nicht. Das passiert, wenn der Webserver nginx ist, der solche Dateien ignoriert, oder wenn Apache die <code>.htaccess</code> nicht beachtet (Einstellung <code>AllowOverride None</code>).',
        'setup.exposed.fixTitle' => 'So behebst du das (eine der Möglichkeiten genügt)',
        'setup.exposed.fix1' => '<strong>Datenordner außerhalb des Web-Ordners ablegen (empfohlen).</strong> Leg auf dem Server einen Ordner an, der nicht über das Internet erreichbar ist, zum Beispiel neben dem Web-Ordner statt darin. PHP muss in ihn schreiben dürfen. Leg dann im Installationsordner, dort wo <code>index.php</code> liegt, eine Datei <code>config.local.php</code> mit diesem Inhalt an (den Pfad ersetzt du durch deinen):',
        'setup.exposed.fix1Path' => '/pfad/zum/ordner/ausserhalb',
        'setup.exposed.fix1After' => 'Lade danach diese Seite neu. Bei einer bestehenden Einrichtung verschiebst du die Datenbankdateien mit in den neuen Ordner.',
        'setup.exposed.fix2' => '<strong>Zugriff in nginx sperren.</strong> Trag in der nginx-Konfiguration deiner Seite diese Regel ein (in Plesk: Domain, „Apache &amp; nginx-Einstellungen“, „Zusätzliche nginx-Anweisungen“):',
        'setup.exposed.fix3' => '<strong>Bei Apache:</strong> Bitte den Hoster, für den Ordner <code>AllowOverride All</code> zu erlauben, damit die mitgelieferte <code>.htaccess</code> wirkt.',
        'setup.exposed.afterDone' => 'Danach diese Seite neu laden: Verschwindet die Warnung, ist die Datenbank geschützt. Behebe das sofort.',
        'setup.exposed.afterForm' => 'Danach diese Seite neu laden: Verschwindet die Warnung, ist die Datenbank geschützt. <strong>Vorher lässt sich die Einrichtung nicht abschließen.</strong>',
        'setup.unknown.title' => 'Datenordner: Bitte von Hand prüfen',
        'setup.unknown.p1' => 'Ob der Datenordner von außen abrufbar ist, konnte nicht automatisch geprüft werden (zum Beispiel, weil der Server sich selbst nicht erreichen kann oder nur im lokalen Netz steht). Das ist wichtig, denn dort liegt die Datenbank.',
        'setup.unknown.p2' => 'Ruf bitte selbst im Browser <code>{url}</code> auf. Es sollte „Verboten“ (403) oder „Nicht gefunden“ (404) erscheinen. Wird stattdessen eine Dateiliste oder ein Inhalt angezeigt, ist der Ordner ungeschützt: Leg ihn dann per Datei <code>config.local.php</code> (Eintrag <code>data_dir</code>) außerhalb des Web-Ordners ab oder sperr ihn in der nginx-Konfiguration.',
        'setup.protected' => '<strong>Datenbank geschützt.</strong> Der Datenordner ist nicht von außen abrufbar (mit einer Testdatei geprüft).',
        'setup.outside' => '<strong>Datenordner außerhalb des Web-Ordners.</strong> Er liegt nicht unter der Adresse dieses Servers und ist darüber nicht abrufbar. Voraussetzung ist, dass er auch in keinem anderen öffentlichen Ordner liegt.',
        'setup.done.lead' => 'Das Administrator-Konto <strong>{name}</strong> wurde angelegt. Diese Einrichtungsseite ist jetzt dauerhaft gesperrt.',
        'setup.done.next' => 'Weiter zur Anmeldung',
        'setup.done.stepsTitle' => 'Nächste Schritte',
        'setup.done.step1' => 'Melde dich mit dem neuen Konto an.',
        'setup.done.step2' => 'Richte den Mailversand ein. Die Seite „Mailversand einrichten“ erscheint gleich nach der Anmeldung und führt dich durch.',
        'setup.done.step3' => 'Bestätige deine eigene Adresse mit dem Code aus der ersten Mail.',
        'setup.done.step4' => 'Prüf unter Einstellungen → Server die „Öffentliche Adresse“. Sie steht in den Kopplungsbefehlen für die Plugins.',
        'setup.done.step5' => 'Kopple deine Geräte und leg bei Bedarf weitere Konten an.',
        'setup.done.stored' => 'Als „Öffentliche Adresse“ gespeichert: <code>{url}</code>. Du kannst sie unter Einstellungen → Server ändern.',
        'setup.done.notStored' => 'Die erkannte Adresse wurde nicht gespeichert, weil sie nicht mit https beginnt. Du kannst sie später unter Einstellungen → Server eintragen.',
        'setup.done.rewriteUnknown' => 'Ob die Umschreibregeln wirken, prüfst du von Hand: Ruf <code>{base}/api/healthz</code> auf, und zeigt der Webserver dort statt einer kurzen tokenlore-Meldung (<code>{"error":…}</code>) eine eigene Fehlerseite, trag unter Einstellungen → Server die „Öffentliche Adresse“ mit <code>/index.php</code> am Ende ein.',
        'setup.lead' => 'Willkommen. Diese Seite richtet deinen tokenlore-Server ein: Sie prüft den Webspace und legt die Datenbank und dein Konto an. Das dauert etwa eine Minute.',
        'setup.first.title' => 'Wichtig: Das erste Konto wird Administrator',
        'setup.first.p1' => 'Das erste Konto, das hier angelegt wird, ist Administrator und hat die volle Kontrolle über diesen Server. Damit das niemand vor dir tut, verlangt die Einrichtung eine kleine Datei, die nur du per FTP in den Datenordner legen kannst (Schritt 3).',
        'setup.first.p2' => 'Bist du nicht der Betreiber dieses Servers (hast du die Seite nur zufällig gefunden), schließ sie bitte. Nach dem Abschluss ist diese Seite dauerhaft gesperrt.',
        'setup.errors.title' => 'Das hat nicht geklappt',
        'setup.checks.title' => '1. Prüfung des Servers',
        'setup.checks.blocking' => '<strong>Die Einrichtung ist erst möglich, wenn die als „Fehler“ markierten Punkte behoben sind.</strong> Behebe sie (die Hinweise stehen oben, im Zweifel hilft der Hoster) und lade diese Seite danach neu.',
        'setup.db.title' => '2. Datenbank und Adressen',
        'setup.rewrite.ok' => '<strong>Umschreibregeln wirken.</strong> Adressen wie <code>{base}/api/…</code> erreichen die Anwendung.',
        'setup.rewrite.failTitle' => 'Umschreibregeln wirken nicht',
        'setup.rewrite.failP1' => 'Der Server arbeitet trotzdem, aber alle Adressen müssen dann <code>/index.php</code> enthalten. Die „Öffentliche Adresse“ für die Plugins wird deshalb so gespeichert:',
        'setup.rewrite.failP2' => 'Für kürzere Adressen: Bei Apache müssen <code>mod_rewrite</code> und <code>AllowOverride All</code> erlaubt sein (der Hoster kann helfen), damit die mitgelieferte <code>.htaccess</code> wirkt. Bei nginx trägst du diese Regel ein (in Plesk bei „Zusätzliche nginx-Anweisungen“):',
        'setup.rewrite.unknown' => '<strong>Umschreibregeln nicht geprüft.</strong> Der Server konnte sich selbst nicht erreichen. Prüf es nach der Einrichtung von Hand: Ruf <code>{base}/api/healthz</code> im Browser auf. Antwortet tokenlore mit einer kurzen Meldung in geschweiften Klammern (<code>{"error":…}</code>), wirken die Regeln. Zeigt der Webserver stattdessen eine eigene Fehlerseite, wirken sie nicht. Trag dann unter Einstellungen → Server die „Öffentliche Adresse“ mit <code>/index.php</code> am Ende ein.',
        'setup.auth.title' => 'Der Authorization-Header kommt nicht an',
        'setup.auth.p1' => 'Die Plugins melden sich mit ihrem Geräteschlüssel im Header <code>Authorization</code> an. Bei einer Probe hat der Webserver diesen Header nicht an PHP weitergegeben. So bleibt jede Lieferung der Plugins mit „nicht angemeldet“ hängen. Die Webseite selbst funktioniert trotzdem.',
        'setup.auth.p2' => 'Das passiert bei Apache, wenn PHP über CGI oder FastCGI läuft. Die mitgelieferte <code>.htaccess</code> enthält dafür Regeln, die hier offenbar nicht wirken. Bitte den Hoster, eine dieser Zeilen für deine Seite zu erlauben oder einzutragen:',
        'setup.auth.p3' => 'Lade diese Seite danach neu. Verschwindet der Hinweis, ist alles in Ordnung.',
        'setup.exposedBlocking' => '<strong>Die Einrichtung ist erst möglich, wenn der Datenordner nicht mehr von außen abrufbar ist.</strong> Behebe das wie oben beschrieben und lade diese Seite danach neu.',
        'setup.proof.title' => '3. Besitz nachweisen',
        'setup.proof.lead' => 'Damit nur du diesen Server einrichten kannst, legst du eine kleine Textdatei in den Datenordner. Das geht nur mit Zugang per FTP oder über den Dateimanager deines Hosters.',
        'setup.proof.step1' => 'Leg auf deinem Rechner eine Textdatei mit dem Namen <code>{file}</code> an.',
        'setup.proof.step2' => 'Schreib genau diesen Code hinein und sonst nichts: <code>{code}</code>',
        'setup.proof.step3' => 'Lade die Datei in den Ordner <code>{folder}</code> im Installationsordner (dort liegen schon <code>.htaccess</code> und <code>index.html</code>).',
        'setup.proof.step3Custom' => 'Lade die Datei in deinen Datenordner (den Ordner, den du in <code>config.local.php</code> eingetragen hast).',
        'setup.proof.hint' => 'Windows blendet Dateiendungen oft aus. Heißt die Datei auf dem Server <code>{file}.txt</code>, benenn sie um. Speichere sie als einfachen Text, etwa mit dem Windows-Editor. Der Code gilt nur in diesem Browser und nur, solange du die Seite spätestens alle zwei Stunden neu lädst; sonst bekommst du einen neuen. Wechselt der Code bei jedem Neuladen, nimmt der Browser keine Cookies an (etwa in einem privaten Fenster); erlaube sie für diese Seite. Nach der Einrichtung löscht der Server die Datei selbst.',
        'setup.proof.found' => '<strong>Datei gefunden.</strong> Der Code stimmt.',
        'setup.proof.missing' => '<strong>Datei noch nicht gefunden.</strong> Lade sie hoch und schick danach das Formular ab (oder lade diese Seite neu, um es zu prüfen).',
        'setup.account.title' => '4. Administrator-Konto anlegen',
        'setup.account.http' => 'Diese Seite wurde nicht verschlüsselt aufgerufen: Das Passwort würde im Klartext durchs Netz gehen. Richte besser zuerst https ein und ruf die Seite damit auf.',
        'setup.field.username' => 'Benutzername',
        'setup.field.usernameHint' => '3 bis 32 Zeichen: Kleinbuchstaben a bis z, Ziffern, Punkt, Unterstrich und Bindestrich.',
        'setup.field.password' => 'Passwort',
        'setup.field.passwordHint' => 'Mindestens 12 Zeichen. Ein Satz aus mehreren Wörtern ist gut zu merken und schwer zu erraten.',
        'setup.field.password2' => 'Passwort wiederholen',
        'setup.field.proxy' => 'Dieser Server steht hinter einem Proxy (zum Beispiel nginx vor Apache)',
        'setup.field.proxyDetected' => '<strong>Proxy erkannt:</strong> Die Anfrage kam über eine lokale Adresse mit dem Header <code>X-Forwarded-For</code>, wie es bei einem vorgeschalteten Proxy üblich ist (etwa in Plesk). Wir empfehlen, das einzuschalten. Dann gelten die Angaben des Proxys zu Adresse, https und Besucher.',
        'setup.field.proxyHint' => 'Nur einschalten, wenn vor dem Webserver ein Proxy steht, der die Header <code>X-Forwarded-*</code> setzt. Falsch eingeschaltet könnten Besucher ihre Adresse vortäuschen und Begrenzungen umgehen. Lässt sich später unter Einstellungen → Server ändern.',
        'setup.submit' => 'Einrichtung abschließen',
        'setup.submitNote' => 'Mit dem Abschluss wird die Datenbank angelegt und das Konto erstellt. Danach ist diese Seite dauerhaft gesperrt.',

        // Errors in the form (plain text)
        'error.csrf' => 'Die Sicherheitsprüfung ist fehlgeschlagen (das Formular war zu lange offen oder Cookies sind gesperrt). Bitte prüf die Eingaben und schick das Formular noch einmal ab.',
        'error.blocking' => 'Die Einrichtung ist erst möglich, wenn die als „Fehler“ markierten Punkte behoben sind.',
        'error.exposed' => 'Der Datenordner ist von außen abrufbar. Die Einrichtung ist erst möglich, wenn das behoben ist (Anleitung unten).',
        'error.proof' => 'Die Datei {file} mit dem angezeigten Code liegt nicht im Datenordner. Leg sie per FTP dorthin (Schritt 3) und schick das Formular dann noch einmal ab.',
        'error.passwordMismatch' => 'Die beiden Passwörter stimmen nicht überein.',
        'error.auth.password_too_short' => 'Passwort zu kurz: mindestens {min} Zeichen',
        'error.auth.invalid_username' => 'Ungültiger Benutzername: 3 bis 32 Zeichen aus a-z, 0-9, Punkt, Unterstrich und Bindestrich',
        'error.auth.username_taken' => 'Benutzername schon vergeben',
        'error.auth.other' => 'Das Konto ließ sich nicht anlegen.',

        // Requirements (plain text, Setup\Requirements)
        'req.php.name' => 'PHP-Version',
        'req.php.ok' => 'PHP {version} ist aktuell genug.',
        'req.php.fail' => 'PHP {version} ist zu alt, nötig ist PHP 8.2 oder neuer. Beim Hoster lässt sich die PHP-Version meist im Kundenbereich umstellen (in Plesk unter „PHP-Einstellungen“).',
        'req.ext.name' => 'PHP-Erweiterung {ext}',
        'req.ext.ok' => 'Vorhanden. {why}',
        'req.ext.fail' => 'Die PHP-Erweiterung {ext} fehlt. {why} Beim Hoster lässt sie sich meist in den PHP-Einstellungen einschalten (in Plesk: „PHP-Einstellungen“, Bereich „Erweiterungen“). Ohne sie läuft tokenlore nicht.',
        'req.why.pdo_sqlite' => 'Sie speichert alle Daten in einer SQLite-Datenbank.',
        'req.why.json' => 'Sie liest und schreibt die Meldungen der Plugins.',
        'req.why.openssl' => 'Sie prüft das hinterlegte Zertifikat und erzeugt Zufallswerte.',
        'req.why.mbstring' => 'Sie verarbeitet Texte mit Umlauten und anderen Sonderzeichen richtig.',
        'req.why.ctype' => 'Sie prüft Eingaben wie Zahlen und Namen.',
        'req.sodium.ok' => 'Vorhanden. Damit prüft tokenlore die Signaturen der Plugins.',
        'req.sodium.fail' => 'Die PHP-Erweiterung sodium fehlt. Damit prüft tokenlore die Signaturen der Plugins. So geht’s: im Hoster-Menü unter „PHP-Einstellungen“ die Erweiterung sodium anschalten (in Plesk im Bereich „Erweiterungen“) und die Seite neu laden. Ohne sie läuft tokenlore nicht.',
        'req.sqlite_version.name' => 'SQLite-Version',
        'req.sqlite_version.ok' => 'SQLite {version} ist aktuell genug.',
        'req.sqlite_version.fail' => 'SQLite {version} ist zu alt. Nötig ist SQLite 3.27 oder neuer. SQLite gehört zu PHP: Eine neuere PHP-Version beim Hoster bringt meist auch ein neueres SQLite mit.',
        'req.sqlite_version.unreadable' => 'Die Version von SQLite ließ sich nicht lesen (meist fehlt pdo_sqlite). Nötig ist SQLite 3.27 oder neuer. SQLite gehört zu PHP: Eine neuere PHP-Version beim Hoster bringt meist auch ein neueres SQLite mit.',
        'req.sqlite_json.name' => 'SQLite-JSON-Funktionen',
        'req.sqlite_json.ok' => 'Vorhanden. Damit wertet die Datenbank die Meldungen der Plugins aus.',
        'req.sqlite_json.fail' => 'Dieses SQLite kennt keine JSON-Funktionen (JSON1). Die Datenbank braucht sie für die Meldungen der Plugins. Eine neuere PHP-Version beim Hoster bringt sie meist mit. Ohne sie läuft tokenlore nicht.',
        'req.argon2id.name' => 'Passwort-Verfahren Argon2id',
        'req.argon2id.ok' => 'Vorhanden. Damit werden Passwörter nach heutigem Stand der Technik gespeichert.',
        'req.argon2id.fail' => 'Dieses PHP kann Passwörter nicht mit Argon2id sichern (es wurde ohne Argon2 gebaut). Wähl beim Hoster eine andere PHP-Version oder frag dort nach. Ohne Argon2id läuft tokenlore nicht.',
        'req.data_dir.name' => 'Datenordner beschreibbar',
        'req.data_dir.ok' => 'Der Ordner für die Datenbank ist vorhanden und beschreibbar.',
        'req.data_dir.fail' => 'In den Datenordner (Standard: der Ordner „data“ neben index.php) lässt sich nichts schreiben, oder er fehlt. Leg den Ordner an und vergib per FTP-Programm Schreibrechte (für den Besitzer, meist 755 oder 775). Liegt er woanders, steht der Pfad als „data_dir“ in der Datei config.local.php.',
        'req.https.name' => 'Verschlüsselte Verbindung (HTTPS)',
        'req.https.ok' => 'Die Seite wurde verschlüsselt aufgerufen.',
        'req.https.fail' => 'Die Seite wurde unverschlüsselt (http) aufgerufen. Das Passwort ginge dann im Klartext durchs Netz, und die Anmeldung im Browser funktioniert nur mit https. Richte beim Hoster ein Zertifikat ein (in Plesk: „Let’s Encrypt“) und ruf die Seite mit https:// auf. Steht der Server hinter einem Proxy, der https übernimmt, schalte unten die Option „Dieser Server steht hinter einem Proxy“ ein.',
        'req.memory.name' => 'Arbeitsspeicher (memory_limit)',
        'req.memory.ok' => 'Mindestens 128 MB stehen zur Verfügung.',
        'req.memory.fail' => 'Pro Anfrage stehen weniger als 128 MB Arbeitsspeicher zur Verfügung. Das kann bei großen Mengen Daten zu Fehlern führen. Beim Hoster lässt sich „memory_limit“ meist in den PHP-Einstellungen anheben.',
        'req.time.name' => 'Laufzeit (max_execution_time)',
        'req.time.ok' => 'Eine Anfrage darf mindestens 30 Sekunden dauern.',
        'req.time.fail' => 'Eine Anfrage wird nach weniger als 30 Sekunden abgebrochen. Große Lieferungen der Plugins könnten abgebrochen werden. Beim Hoster lässt sich „max_execution_time“ meist in den PHP-Einstellungen anheben.',
        'req.post.name' => 'Upload-Größe (post_max_size)',
        'req.post.ok' => 'Mindestens 8 MB je Lieferung sind erlaubt.',
        'req.post.fail' => 'Das Limit für eine Anfrage liegt unter 8 MB. Große Lieferungen der Plugins würden abgelehnt. Beim Hoster lässt sich „post_max_size“ meist in den PHP-Einstellungen anheben.',

        // Old database
        'old.title' => 'tokenlore: Datenbank neu einrichten',
        'old.h1' => 'Die Datenbank stammt von einer älteren Version',
        'old.whatTitle' => 'Was los ist',
        'old.what' => 'Diese tokenlore-Version speichert die Zahlen anders als die Version, mit der du deinen Server eingerichtet hast. Deine bisherige Datenbank kann sie nicht weiterbenutzen und stellt sie auch nicht selbst um. Damit nichts kaputtgeht, ändert der Server an ihr nichts und zeigt nur diese Seite.',
        'old.stepsTitle' => 'So geht es weiter',
        'old.step1' => '<strong>Sichern:</strong> Lade per FTP den ganzen Datenordner auf deinen Rechner herunter. Das ist der Ordner <code>data</code> im Installationsordner oder der Ordner, der in deiner <code>config.local.php</code> steht. Darin liegt die Datenbank, eine Datei mit einem Namen wie <code>tokenlore-….sqlite</code>.',
        'old.step2' => '<strong>Löschen:</strong> Lösche auf dem Server im Datenordner die Datei <code>tokenlore-….sqlite</code> und, falls vorhanden, die Dateien gleichen Namens mit <code>-wal</code> und <code>-shm</code> am Ende. Die übrigen Dateien im Datenordner lässt du liegen.',
        'old.step3' => '<strong>Neu einrichten:</strong> Lade diese Seite neu. Es erscheint die Einrichtung wie beim ersten Mal; du legst dein Konto neu an. Konten, Geräte und Zahlen der alten Datenbank sind danach auf dem Server weg, in deiner Sicherung bleiben sie erhalten.',
        'old.step4' => '<strong>Rechner neu koppeln:</strong> Hol auf der Webseite für jeden Rechner einen Kopplungscode und koppel ihn neu. Das Plugin schickt danach alles aus seinem Archiv auf dem Rechner erneut, auch die Zahlen von früher.',

        // Plain-text errors (ErrorCode::text)
        'plain.not_found' => 'Nicht gefunden',
        'plain.method_not_allowed' => 'Methode nicht erlaubt',
        'plain.request_too_large' => 'Anfrage zu groß',
        'plain.unsupported_media_type' => 'Nicht unterstützter Inhaltstyp',
        'plain.internal_error' => 'Interner Fehler',
    ];

    private const EN = [
        'lang.label' => 'Language',
        'badge.ok' => 'OK',
        'badge.fail' => 'Error',
        'badge.warn' => 'Warning',
        'badge.unclear' => 'Unclear',
        'badge.open' => 'Pending',

        'setup.title.done' => 'Setup complete',
        'setup.title.form' => 'Set up tokenlore',
        'setup.exposed.title' => 'Serious warning: the database can be reached from outside',
        'setup.exposed.p1' => 'The server just ran a test: a file from the data folder can be downloaded over the internet. This folder holds the database with all usage data and the password check values. Anyone who knows the file name could download it. The name is random and hard to guess, but this must not stay this way.',
        'setup.exposed.p2' => 'The protection that comes with tokenlore (the file <code>.htaccess</code> in the folder <code>data</code>) does not work here. This happens when the web server is nginx, which ignores such files, or when Apache ignores the <code>.htaccess</code> (setting <code>AllowOverride None</code>).',
        'setup.exposed.fixTitle' => 'How to fix it (any one of these is enough)',
        'setup.exposed.fix1' => '<strong>Move the data folder outside the web folder (recommended).</strong> Create a folder on the server that can’t be reached over the internet, for example next to the web folder instead of inside it. PHP must be allowed to write to it. Then, in the installation folder where <code>index.php</code> is, create a file <code>config.local.php</code> with this content (replace the path with yours):',
        'setup.exposed.fix1Path' => '/path/to/folder/outside',
        'setup.exposed.fix1After' => 'Then reload this page. If tokenlore is already set up, move the database files to the new folder too.',
        'setup.exposed.fix2' => '<strong>Block access in nginx.</strong> Add this rule to your site’s nginx configuration (in Plesk: domain, “Apache &amp; nginx Settings”, “Additional nginx directives”):',
        'setup.exposed.fix3' => '<strong>With Apache:</strong> Ask your host to allow <code>AllowOverride All</code> for the folder, so the included <code>.htaccess</code> takes effect.',
        'setup.exposed.afterDone' => 'Then reload this page: if the warning is gone, the database is protected. Fix this right away.',
        'setup.exposed.afterForm' => 'Then reload this page: if the warning is gone, the database is protected. <strong>Until then, setup can’t be finished.</strong>',
        'setup.unknown.title' => 'Data folder: please check by hand',
        'setup.unknown.p1' => 'Whether the data folder can be reached from outside couldn’t be checked automatically (for example because the server can’t reach itself or is only on a local network). This matters, because the database lives there.',
        'setup.unknown.p2' => 'Please open <code>{url}</code> in your browser yourself. You should see “Forbidden” (403) or “Not Found” (404). If you see a list of files or some content instead, the folder is unprotected: then move it outside the web folder with the file <code>config.local.php</code> (entry <code>data_dir</code>) or block it in the nginx configuration.',
        'setup.protected' => '<strong>Database protected.</strong> The data folder can’t be reached from outside (checked with a test file).',
        'setup.outside' => '<strong>Data folder outside the web folder.</strong> It isn’t under this server’s address and can’t be reached through it. This assumes it isn’t inside any other public folder either.',
        'setup.done.lead' => 'The admin account <strong>{name}</strong> has been created. This setup page is now locked for good.',
        'setup.done.next' => 'Continue to sign in',
        'setup.done.stepsTitle' => 'Next steps',
        'setup.done.step1' => 'Sign in with the new account.',
        'setup.done.step2' => 'Set up sending mail. The page “Set up sending mail” appears right after you sign in and walks you through it.',
        'setup.done.step3' => 'Confirm your own address with the code from the first mail.',
        'setup.done.step4' => 'Check the “Public address” under Settings → Server. It goes into the pairing commands for the plugins.',
        'setup.done.step5' => 'Pair your devices and create more accounts if you need them.',
        'setup.done.stored' => 'Saved as “Public address”: <code>{url}</code>. You can change it under Settings → Server.',
        'setup.done.notStored' => 'The detected address wasn’t saved because it doesn’t start with https. You can enter it later under Settings → Server.',
        'setup.done.rewriteUnknown' => 'Check by hand whether the rewrite rules work: open <code>{base}/api/healthz</code>. If the web server shows its own error page there instead of a short tokenlore message (<code>{"error":…}</code>), enter the “Public address” under Settings → Server with <code>/index.php</code> at the end.',
        'setup.lead' => 'Welcome. This page sets up your tokenlore server: it checks your web space and creates the database and your account. It takes about a minute.',
        'setup.first.title' => 'Important: the first account becomes the admin',
        'setup.first.p1' => 'The first account created here is the admin and has full control over this server. So that nobody gets there before you, setup asks for a small file that only you can put into the data folder via FTP (step 3).',
        'setup.first.p2' => 'If you aren’t the operator of this server (if you just came across this page), please close it. Once setup is finished, this page is locked for good.',
        'setup.errors.title' => 'That didn’t work',
        'setup.checks.title' => '1. Server check',
        'setup.checks.blocking' => '<strong>Setup is only possible once the items marked “Error” are fixed.</strong> Fix them (the hints are above; if in doubt, your host can help) and then reload this page.',
        'setup.db.title' => '2. Database and addresses',
        'setup.rewrite.ok' => '<strong>Rewrite rules work.</strong> Addresses like <code>{base}/api/…</code> reach the app.',
        'setup.rewrite.failTitle' => 'Rewrite rules don’t work',
        'setup.rewrite.failP1' => 'The server still works, but then every address has to contain <code>/index.php</code>. That’s why the “Public address” for the plugins is saved like this:',
        'setup.rewrite.failP2' => 'For shorter addresses: with Apache, <code>mod_rewrite</code> and <code>AllowOverride All</code> must be allowed (your host can help), so the included <code>.htaccess</code> takes effect. With nginx, add this rule (in Plesk under “Additional nginx directives”):',
        'setup.rewrite.unknown' => '<strong>Rewrite rules not checked.</strong> The server couldn’t reach itself. Check it by hand after setup: open <code>{base}/api/healthz</code> in your browser. If tokenlore answers with a short message in curly brackets (<code>{"error":…}</code>), the rules work. If the web server shows its own error page instead, they don’t. In that case, enter the “Public address” under Settings → Server with <code>/index.php</code> at the end.',
        'setup.auth.title' => 'The Authorization header doesn’t get through',
        'setup.auth.p1' => 'The plugins identify themselves with their device key in the <code>Authorization</code> header. In a test, the web server didn’t pass this header on to PHP. Every delivery from the plugins would then get stuck with “not signed in”. The website itself still works.',
        'setup.auth.p2' => 'This happens with Apache when PHP runs via CGI or FastCGI. The included <code>.htaccess</code> has rules for this, but they don’t seem to work here. Ask your host to allow or add one of these lines for your site:',
        'setup.auth.p3' => 'Then reload this page. If the notice is gone, everything is fine.',
        'setup.exposedBlocking' => '<strong>Setup is only possible once the data folder can no longer be reached from outside.</strong> Fix this as described above and then reload this page.',
        'setup.proof.title' => '3. Prove you own the server',
        'setup.proof.lead' => 'So that only you can set up this server, you put a small text file into the data folder. You can only do that with FTP access or your host’s file manager.',
        'setup.proof.step1' => 'On your computer, create a text file named <code>{file}</code>.',
        'setup.proof.step2' => 'Put exactly this code in it and nothing else: <code>{code}</code>',
        'setup.proof.step3' => 'Upload the file to the folder <code>{folder}</code> in the installation folder (<code>.htaccess</code> and <code>index.html</code> are already there).',
        'setup.proof.step3Custom' => 'Upload the file to your data folder (the folder you entered in <code>config.local.php</code>).',
        'setup.proof.hint' => 'Windows often hides file extensions. If the file on the server is called <code>{file}.txt</code>, rename it. Save it as plain text, for example with Notepad. The code only works in this browser, and only as long as you reload the page at least every two hours; otherwise you get a new one. If the code changes every time you reload, your browser isn’t accepting cookies (for example in a private window); allow them for this site. After setup, the server deletes the file itself.',
        'setup.proof.found' => '<strong>File found.</strong> The code is correct.',
        'setup.proof.missing' => '<strong>File not found yet.</strong> Upload it and then submit the form (or reload this page to check).',
        'setup.account.title' => '4. Create the admin account',
        'setup.account.http' => 'This page wasn’t opened over an encrypted connection: your password would travel across the network in plain text. Better set up https first and open the page with it.',
        'setup.field.username' => 'Username',
        'setup.field.usernameHint' => '3 to 32 characters: lowercase letters a to z, digits, dot, underscore and hyphen.',
        'setup.field.password' => 'Password',
        'setup.field.passwordHint' => 'At least 12 characters. A sentence of several words is easy to remember and hard to guess.',
        'setup.field.password2' => 'Repeat password',
        'setup.field.proxy' => 'This server is behind a proxy (for example nginx in front of Apache)',
        'setup.field.proxyDetected' => '<strong>Proxy detected:</strong> the request came from a local address with the <code>X-Forwarded-For</code> header, as is usual with a proxy in front (for example in Plesk). We recommend turning this on. Then the proxy’s details on address, https and visitor are used.',
        'setup.field.proxyHint' => 'Only turn this on if there is a proxy in front of the web server that sets the <code>X-Forwarded-*</code> headers. If it is on by mistake, visitors could fake their address and get around limits. You can change this later under Settings → Server.',
        'setup.submit' => 'Finish setup',
        'setup.submitNote' => 'Finishing creates the database and the account. After that, this page is locked for good.',

        'error.csrf' => 'The security check failed (the form was open too long or cookies are blocked). Please check your entries and submit the form again.',
        'error.blocking' => 'Setup is only possible once the items marked “Error” are fixed.',
        'error.exposed' => 'The data folder can be reached from outside. Setup is only possible once this is fixed (instructions below).',
        'error.proof' => 'The file {file} with the code shown isn’t in the data folder. Put it there via FTP (step 3) and then submit the form again.',
        'error.passwordMismatch' => 'The two passwords don’t match.',
        'error.auth.password_too_short' => 'Password too short: at least {min} characters',
        'error.auth.invalid_username' => 'Invalid username: 3 to 32 characters from a-z, 0-9, dot, underscore and hyphen',
        'error.auth.username_taken' => 'Username already taken',
        'error.auth.other' => 'The account couldn’t be created.',

        'req.php.name' => 'PHP version',
        'req.php.ok' => 'PHP {version} is recent enough.',
        'req.php.fail' => 'PHP {version} is too old; PHP 8.2 or newer is needed. You can usually switch the PHP version in your host’s customer area (in Plesk under “PHP Settings”).',
        'req.ext.name' => 'PHP extension {ext}',
        'req.ext.ok' => 'Available. {why}',
        'req.ext.fail' => 'The PHP extension {ext} is missing. {why} You can usually turn it on in your host’s PHP settings (in Plesk: “PHP Settings”, section “Extensions”). tokenlore doesn’t run without it.',
        'req.why.pdo_sqlite' => 'It stores all data in an SQLite database.',
        'req.why.json' => 'It reads and writes the plugins’ messages.',
        'req.why.openssl' => 'It checks the stored certificate and creates random values.',
        'req.why.mbstring' => 'It handles text with accents and other special characters correctly.',
        'req.why.ctype' => 'It checks input such as numbers and names.',
        'req.sodium.ok' => 'Available. tokenlore uses it to check the plugins’ signatures.',
        'req.sodium.fail' => 'The PHP extension sodium is missing. tokenlore uses it to check the plugins’ signatures. Here’s how: in your host’s menu under “PHP Settings”, turn on the sodium extension (in Plesk in the “Extensions” section) and reload the page. tokenlore doesn’t run without it.',
        'req.sqlite_version.name' => 'SQLite version',
        'req.sqlite_version.ok' => 'SQLite {version} is recent enough.',
        'req.sqlite_version.fail' => 'SQLite {version} is too old. SQLite 3.27 or newer is needed. SQLite comes with PHP: a newer PHP version at your host usually brings a newer SQLite too.',
        'req.sqlite_version.unreadable' => 'The SQLite version couldn’t be read (usually pdo_sqlite is missing). SQLite 3.27 or newer is needed. SQLite comes with PHP: a newer PHP version at your host usually brings a newer SQLite too.',
        'req.sqlite_json.name' => 'SQLite JSON functions',
        'req.sqlite_json.ok' => 'Available. The database uses them to read the plugins’ messages.',
        'req.sqlite_json.fail' => 'This SQLite has no JSON functions (JSON1). The database needs them for the plugins’ messages. A newer PHP version at your host usually includes them. tokenlore doesn’t run without them.',
        'req.argon2id.name' => 'Password hashing Argon2id',
        'req.argon2id.ok' => 'Available. Passwords are stored with it to today’s standards.',
        'req.argon2id.fail' => 'This PHP can’t protect passwords with Argon2id (it was built without Argon2). Pick a different PHP version at your host or ask them. tokenlore doesn’t run without Argon2id.',
        'req.data_dir.name' => 'Data folder writable',
        'req.data_dir.ok' => 'The folder for the database exists and is writable.',
        'req.data_dir.fail' => 'Nothing can be written to the data folder (by default the folder “data” next to index.php), or it is missing. Create the folder and give it write permission with your FTP program (for the owner, usually 755 or 775). If it is somewhere else, its path is set as “data_dir” in the file config.local.php.',
        'req.https.name' => 'Encrypted connection (HTTPS)',
        'req.https.ok' => 'The page was opened over an encrypted connection.',
        'req.https.fail' => 'The page was opened without encryption (http). Your password would then travel across the network in plain text, and signing in on the website only works with https. Set up a certificate at your host (in Plesk: “Let’s Encrypt”) and open the page with https://. If the server is behind a proxy that handles https, turn on the option “This server is behind a proxy” below.',
        'req.memory.name' => 'Memory (memory_limit)',
        'req.memory.ok' => 'At least 128 MB are available.',
        'req.memory.fail' => 'Less than 128 MB of memory is available per request. This can cause errors with large amounts of data. You can usually raise “memory_limit” in your host’s PHP settings.',
        'req.time.name' => 'Run time (max_execution_time)',
        'req.time.ok' => 'A request may run for at least 30 seconds.',
        'req.time.fail' => 'Requests are stopped after less than 30 seconds. Large deliveries from the plugins could be cut off. You can usually raise “max_execution_time” in your host’s PHP settings.',
        'req.post.name' => 'Upload size (post_max_size)',
        'req.post.ok' => 'At least 8 MB per delivery are allowed.',
        'req.post.fail' => 'The size limit for a request is below 8 MB. Large deliveries from the plugins would be turned away. You can usually raise “post_max_size” in your host’s PHP settings.',

        'old.title' => 'tokenlore: set up the database again',
        'old.h1' => 'The database is from an older version',
        'old.whatTitle' => 'What’s going on',
        'old.what' => 'This version of tokenlore stores the numbers differently from the version you set up your server with. It can’t keep using your existing database and doesn’t convert it either. So that nothing breaks, the server leaves it untouched and only shows this page.',
        'old.stepsTitle' => 'What to do next',
        'old.step1' => '<strong>Back up:</strong> download the whole data folder to your computer via FTP. That is the folder <code>data</code> in the installation folder, or the folder named in your <code>config.local.php</code>. The database is in it, a file with a name like <code>tokenlore-….sqlite</code>.',
        'old.step2' => '<strong>Delete:</strong> on the server, in the data folder, delete the file <code>tokenlore-….sqlite</code> and, if they exist, the files with the same name ending in <code>-wal</code> and <code>-shm</code>. Leave the other files in the data folder alone.',
        'old.step3' => '<strong>Set up again:</strong> reload this page. Setup appears just like the first time; you create your account again. Accounts, devices and numbers from the old database are then gone from the server, but they stay in your backup.',
        'old.step4' => '<strong>Pair your computers again:</strong> on the website, get a pairing code for each computer and pair it again. The plugin then sends everything from its archive on the computer again, including the older numbers.',

        'plain.not_found' => 'Not found',
        'plain.method_not_allowed' => 'Method not allowed',
        'plain.request_too_large' => 'Request too large',
        'plain.unsupported_media_type' => 'Unsupported media type',
        'plain.internal_error' => 'Internal error',
    ];
}
