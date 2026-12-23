# Changelog

What changes for you as an operator, per version. Format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), versions follow [Semantic Versioning](https://semver.org/). How to install an update: [docs/betrieb.md](docs/betrieb.md#5-updates). Entries up to 0.6.1 are in German. <!-- doku-ok: Ziel liegt im veröffentlichten Stand -->

## 0.12.0 – 2026-12-23

### Changed

- If the database refuses to change the server ID, the message in your host's error log is now English ("server_id is immutable"). The update applies this itself on the first request.
- The language you pick on the website also applies to the setup page and the page for old databases, and the other way round. Switching on one page no longer leaves the other in the old language. If you had picked different languages, the one from the website applies after the update.
- tokenlore works in a folder with a space or an umlaut in its name as in any other: the setup page appears instead of an error (500) over http, checks the data folder itself and saves the "Public address", and the pairing command and invitation links lead to the right place. In addresses such a folder appears the way browsers write it, for example `https://example.com/z%C3%A4hler` for `zähler`. You can type the "Public address" with the space or umlaut; tokenlore converts it. If your tokenlore is in a folder without such characters, its address stays as it is.
- If a proxy shows tokenlore under another path than its folder on the server, old page addresses such as `/models` lead to the website instead of ending in "too many redirects" or "Not found".

### Fixed

- If you open a page while signed out, or your session expires while you use the website, signing in takes you to the page you wanted. Before, you often ended up on the overview, depending on how fast the server answered.
- The emergency access stays open. Before, with a slow server, the website could jump back to the sign-in page shortly after you opened it from there.

## 0.11.0 – 2026-12-23

### Added

- Under "Members", an invitation that expired, was withdrawn or whose address is already in use has the button "Remove". It takes the invitation off the list at once; without it, the invitation still disappears after 7 days.
- **Estimated API costs.** The new page "Costs" shows what your usage would have cost at Anthropic's list prices, for the period in the time filter at the top: per day (per hour for a single day), by model and by token kind, with fast mode, large requests and web searches included. Each request counts with the price of its day. Bars compare the last twelve months. The overview and the team overview have a tile with the costs of the chosen period. It is an estimate; with a subscription you don't pay per token. Details: [docs/betrieb.md](docs/betrieb.md#10-estimated-api-costs). <!-- doku-ok: Ziel liegt im veröffentlichten Stand -->
- **Team costs.** You as admin, and members with the team overview, see the costs of everyone together or of a single member in the team overview and can choose the same on the page "Costs". These members then also see the others' estimated costs, also per hour of a single day, the number of their web searches, and the period and tokens of their history from before tokenlore. The notice in each member's account and the page "Privacy" say so; tell your members before you update.
- **New prices come with an update.** The prices are part of the program, your server never loads them from the internet. A new Claude model shows "Price unknown" until you install a version that knows its price; the days before are then calculated too.
- "Technical" has the section "On the web": how often Claude searched and how many pages it fetched, per day. What it searched for and which addresses it fetched never reach the server.

### Changed

- After this update the server recalculates its totals by itself. Until that is done, all numbers are correct, but pages may load more slowly.
- On your phone, the values in "Tokens per day", in the model mix and in the iceberg stay visible after a tap until you tap somewhere else. A day without requests no longer says "Legacy data" there.
- "See all time" on a page without requests in the chosen period keeps the chosen member, account and device.
- Opening the sign-in page while you are already signed in no longer flashes the sign-in page before the overview appears. If your server answers slowly, the page stays empty for up to 4 seconds.
- **A mistake in `mail.local.php` no longer stops the website.** Two commas in a row, for example, used to make the website fail for everyone signed in. The page "Set up sending mail" names the line instead. For this, tokenlore only reads the file and doesn't run it: PHP code of your own in it, such as `getenv(…)`, no longer works; enter fixed values as in the template.
- The page says so when the file isn't saved as UTF-8, or when a value is too long or contains a line break or tab.
- If your password contains a `'` or a `\`, put a `\` in front of it. The page and its messages say so.
- If `mail.local.php` is readable for other users of the server, tokenlore restricts it to its owner (permissions 600) where it can.
- The page "Set up sending mail" says that you can create the file directly in your host's file manager, and advises a mailbox only for tokenlore with a password used nowhere else.
- On hosting without PHP-FPM or LiteSpeed, "Forgot your password?" answers right away instead of after 5 seconds, and the answer to "Change address" is complete even if your host compresses it.
- A mail server that answers very slowly no longer keeps a check or a mail going beyond the time limit; the message then says that the server can be reached but answers too slowly.

## 0.10.0 – 2026-12-11

### Added

- **An update takes effect only once all files are uploaded.** Every version comes with a list of its program files (`install-manifest.json`). While a file is missing or only half uploaded, the website shows the page "Update in progress" with the files still missing, reloads itself, and the server touches neither the program nor the database; the plugins send their numbers later, nothing gets lost. This also applies while a file is only a few bytes long. File times copied from a computer whose clock runs ahead do not slow the server down. As soon as the last file is there, everything continues by itself, including the database update. There is nothing to click. If you change a program file by hand, the page names that file until you upload the original again; `.htaccess`, `config.local.php` and `mail.local.php` are not checked. Details: [docs/betrieb.md](docs/betrieb.md#5-updates). <!-- doku-ok: Ziel liegt im veröffentlichten Stand -->
- **This protection starts with the update after this one.** While you upload this version, the old program runs without the check, as before; follow the update steps as usual.
- A website that is already open shows the notice "Update in progress" during an update and tries again by itself instead of showing an error.

### Changed

- Opening the sign-in page while you are already signed in takes you straight to the overview (or the page you wanted) instead of asking for your password again.
- Under "Members", the admin rows, yours included, now show when the account last sent, like the other members. On a phone, the buttons of the card "Team overview" move below the title instead of squeezing it into one letter per line.
- A status that is fine is green: "✓ confirmed" for your email address, "active" for a device, and on Settings → Server "✓ Enabled" for sodium and "✓ Set up" for sending mail.

## 0.9.0 – 2026-12-09

### Added

- **Team overview for members.** As admin you can let individual members see the team overview: under "Members", open a member's card and click the switch "Team overview", or use "All on" and "All off" on the card "Team overview" above the list. A green eye in the list shows who sees it. After the update it is off for everyone, and new members start with it off. These members see the team page like you (totals, models, days, times of day, leaderboards, with user names), but no device, account, project or tool names and no email addresses, and they can't manage anything. Tell your members before you switch it on; the notice in their account and the page "Privacy" say it too. Details: [docs/betrieb.md](docs/betrieb.md#team-overview-for-members). <!-- doku-ok: Ziel liegt im veröffentlichten Stand -->

## 0.8.0 – 2026-12-04

### Added

- **After the update, first create the file for sending mail.** tokenlore sends invitations, codes and notices by mail, and sending mail is required. Create `mail.local.php` next to `index.php` with the details of a mailbox (SMTP server, port 587 with STARTTLS or 465 with TLS, username, password, sender address and the return address `bounce_to`). As admin you see only the page "Set up sending mail" until "Check again" has worked: three steps, the template with a comment next to every field and the example values to replace in green, "Copy template" below it, and a short explanation of every field. Members see a note to wait. Your devices keep sending the whole time. Step by step: [docs/betrieb.md](docs/betrieb.md#sending-mail). <!-- doku-ok: Ziel liegt im veröffentlichten Stand -->
- `mail.local.php` needs the field `bounce_to`: the address of your mailbox, where reports about mails that couldn't be delivered go. `from` is the sender your recipients see; it may be an address that doesn't exist, such as `tokenlore-noreply@…`, so replies don't fill your mailbox. If your mail server refuses that sender, the first mail fails with its answer; then you enter your mailbox address as `from`.
- Every mail is marked as sent automatically (`Auto-Submitted`, `X-Auto-Response-Suppress`), so out-of-office replies and similar automatic answers don't come back.
- PHP's `mail()` instead of SMTP works only if PHP on your hosting runs with PHP-FPM or LiteSpeed; otherwise the page says so, and you use SMTP. With `mail()`, invitations and test mails can keep you waiting if your host's mail program is slow.
- On a new installation you create the admin account first, without `mail.local.php`; right after the first sign-in you set up sending mail on the page "Set up sending mail".
- **Sign in with your username or your email address**, on the sign-in page and for emergency access. Upper and lower case don't matter for the address.
- Every account needs a confirmed email address: after signing in, you enter it and type in a code from the mail. You change your address under Settings → Security with your password; the old address gets a notice.
- **Invite by mail:** under "Members", "Invite", you enter only the address and the language of the mail (German or English). The mail has the link (valid 7 days, once), your server's address and short steps for setting up the plugin. The invited person chooses username and password and lands on "Add a device". Open invitations can be sent again or withdrawn. If someone is already signed in in that browser, the invitation page says that creating the account ends that sign-in.
- **"Forgot your password?"** on the sign-in page: everyone, the admin included, gets a code by mail and chooses a new password on the same page, in three steps: address, code with "Check code", and only then the new password. "Send a new code" sends another code after a minute; every wrong code counts as a failed attempt, also one that is too short or too long. Afterwards all other sign-ins end, and the address gets a notice. As admin you can set or change a member's address (for example if they lost their mailbox).
- Wherever you choose a new password (invitation, "Forgot your password?", emergency access), you type it twice, so a typo doesn't lock you out.
- Under Settings → Server, "Sending mail" shows whether sending is set up, with sender and return address (never username or password), and has "Send test mail". If a mail fails, you see "Sending mail is failing" with the reason at the top of every page until a mail goes out again.
- Limits against floods of mails: per account a code for "Forgot your password?" and a code for confirming an address each at most once a minute and 5 a day, and at most 20 code mails an hour for the whole server.

### Changed

- Invitation links with a 6-digit code and the button "Reset password" are gone. Links from before the update no longer work; invite people again by mail.
- Without PHP-FPM or LiteSpeed, every request for "Forgot your password?" and for a confirmation code keeps a PHP process busy for 5 seconds, so that the duration gives nothing away; your browser gets the answer right away.
- The mails for "Forgot your password?" name your server's address only if it is stored as "Public address" under Settings → Server.
- With Apache, `mail.local.php` and copies of `config.local.php` and `mail.local.php` (such as `.bak` or `~`) are locked. **If you run nginx without Apache, add the new lines for `mail.local.php` and `config.local.php` from the guide** ([option B](docs/betrieb.md#nginx)); otherwise nginx can deliver copies such as `mail.local.php.bak`, or the file itself if `<?php` is missing at its beginning, as text with your mailbox password. <!-- doku-ok: Ziel liegt im veröffentlichten Stand -->
- The template for `mail.local.php` says in a comment that `<?php` must stay the very first line: without it, the web server can show the file with your mailbox password.
- On the English website, the link in the headline reads "Add a device", like the page it opens.
- An account locked after ten wrong passwords gets the same message on the sign-in page as for a wrong password, so nobody can tell from outside whether an address belongs to an account. The lock still lasts 15 minutes.
- Emergency access: after "Check file" the page tells you if the file is missing or doesn't match, and asks for the account and the new password only once the file is right. Afterwards it names the username and, if the account has one, the email address you can sign in with.
- The language switch in the header and the menu reads "DE" and "EN".
- The overview of an account without any numbers yet shows only the welcome; the charts appear with the first delivery.
- "Members": every account and every invitation is a card of its own; "Send again" and "Withdraw" sit side by side; "Invited" and "Members" show no count.
- Settings in one column, without the card "Language and appearance" (language and mode are in the header). Every setting shows its value and opens its form only with "Change …", with "Cancel". Your username is under "Security", next to address, password and sessions.

### Docs

- The operations guide explains sending mail with a Plesk example, invitations by mail, "Forgot your password?", email addresses and limits, and what to do when mails don't arrive. It describes setup without sending mail, the new template, signing in with name or address and the settings with "Change …". The security notes and the privacy page describe which addresses, invitations and codes your server stores.

## 0.7.3 – 2026-12-02

### Changed

- Sessions, "Session length": sessions with just one request have no length, so the chart leaves them out and names their number below it. The "usually" value no longer shows 1 min just because of them.
- Sessions: "very large" marks only sessions that really stand out. Many sessions with just one request made almost every session count as very large.

## 0.7.2 – 2026-12-02

### Changed

- The icon your hosting panel (for example Plesk) shows for tokenlore is always the light one, so it fits the panel's light page even when your computer is in dark mode. In the browser tab the icon still follows light and dark mode.

## 0.7.1 – 2026-12-02

### Changed

- The small icon in the browser tab follows light and dark mode: white with a green frame in light mode, black in dark mode.

## 0.7.0 – 2026-12-02

### Changed

- The website shows error messages in your chosen language. Short error pages outside the website (such as "Not found") are German if your browser prefers German, otherwise English.
- The setup page and the old-database page follow your language, with a DE/EN switch: German if your browser prefers German, otherwise English, and your choice with the switch wins (a cookie remembers it).
- Error messages Claude Code shows when pairing or sending are in English, and so are the error-log messages for more than one database in the data folder and for a database newer than your tokenlore version.
- All messages tokenlore writes to your host's error log are in English. The security log uses English keys and event names, for example `security {"event":"pairing_failed","user":0,"ip":"…"}`. If you set up log filters or alerts for these lines, adjust them.

### Docs

- The README, the security notes and the operations guide (`docs/betrieb.md`) are in English, and so are new entries in this changelog. Buttons and pages of the website are named as they appear when you switch it to English.
- The link to the data format in the README points to the right file in the plugin repo.

## 0.6.1 – 2026-12-01

### Geändert

- Die Diagramme stehen auf breiten Bildschirmen genau in der Mitte, das Menü links direkt daneben. Das Zeichen oben beginnt dort, wo die Diagramme beginnen, die Knöpfe oben rechts enden, wo sie enden.

## 0.6.0 – 2026-11-30

### Neu

- Unter Einstellungen → Server siehst du, ob die Summen für die schnelle Auswertung fertig sind, und kannst sie mit „Summen neu berechnen“ neu aufbauen lassen. Nötig ist das nur, wenn dir Zahlen falsch vorkommen.
- Die Webseite hat einen neuen Rahmen: Die Kopfzeile bleibt beim Scrollen stehen, das Menü steht links in Gruppen, auf schmalen Bildschirmen hinter ☰. Oben rechts siehst du, wann zuletzt Daten ankamen; ein Klick lädt neu. Wechselst du zurück in den Tab, lädt die Seite von selbst neu.
- Zeitraum frei wählbar: Heute, Gestern, 7 Tage, 30 Tage, Alles oder im Kalender ein Tag oder eine Spanne. Der Kalender beginnt mit dem ersten Tag, an dem Daten da sind.
- Die Übersicht zeigt, welche Modelle du nutzt, woraus deine Token bestehen (als Eisberg: oben die Arbeit, unten das Wiederlesen aus dem Cache; die Wasserlinie folgt den Anteilen), Token pro Tag nach Art mit und ohne Cache und woher die Token kommen (Geräte und Konten; ein Balken ist so weit gefüllt wie sein Anteil). Oben steht, wie viele Token es an wie vielen Tagen waren, darunter Sitzungen, aktive Tage, deine längste Sitzung und dein Rekordtag. Beim Überfahren oder Antippen siehst du die Werte sofort.
- Im Menü steht die Version deines Servers, nur nach der Anmeldung.
- Neues Zeichen für tokenlore, auch im Browser-Tab.
- Die Seite Modelle zeigt jedes Modell mit Anteilsbalken, Anfragen und Zeitraum.
- Die Seite eines Modells zeigt oben Rekorde und Gedächtnis-Quote, darunter Tagesuhr und Wochenrhythmus, dann wer es ruft (du, Agenten, Plugins, mit den fleißigsten Agenten), was aus 100 Anfragen wird (Werkzeug, Antwort, abgeschnitten), welche Werkzeuge es nutzt, wie viel es nachdenkt und wie lange pro Anfrage, zuletzt Token pro Tag.
- Das Menü links ist neu sortiert: Auswertung, Team (nur für den Admin) und Persönlich. Neu darin: Sitzungen und Technik.
- Die Seite Sitzungen zeigt, wie viele Sitzungen du startest und an welchen Wochentagen, ob diese Woche mehr oder weniger los war als sonst, wie lange deine Sitzungen meist dauern, wie groß sie sind, welche Sitzungen die meisten Token hatten und deine Rekorde: die längste, größte und schnellste Sitzung.
- Die Einstellungen sind in Reiter aufgeteilt: Allgemein, Geräte & Konten, Sicherheit und für den Admin Server. Die Server-Einstellungen findest du unter Einstellungen → Server statt unter Team; alte Lesezeichen führen weiter dorthin.
- Die Team-Übersicht (für den Admin) ist aufgebaut wie deine Übersicht und zeigt Bestenlisten als Siegertreppchen: wer die meisten Token, die meisten Sitzungen, die längste Sitzung und die meisten aktiven Tage hat.
- Die Seite Technik zeigt, wie oft dein Cache trifft, wie oft er danebenliegt und warum (Cache war kalt, Prompt geändert, Cache abgelaufen) und wie viel neu in den Cache geschrieben wird, für 1 Stunde oder 5 Minuten. Darunter siehst du, zu welcher Uhrzeit und an welchen Tagen du an ein Limit gestoßen bist oder Claude überlastet war; zeigst oder tippst du auf einen Tag, steht dort, was passiert ist.
- Die Webseite scrollt deutlich flüssiger, vor allem auf langen Seiten und schwächeren Rechnern.
- Im dunklen Modus heben sich das aufgeklappte Menü und der Kalender so deutlich von der Seite ab wie im hellen Modus.
- Der Filter oben neben dem Zeitraum kennt neben dem Konto auch das Gerät: Ein Knopf „Filter“, darin wählst du Konto, Gerät oder beides, zum Beispiel „Firma · Laptop“. Kombinationen ohne Daten sind blass. Das ✕ am Knopf setzt den Filter zurück. In „Woher kommen die Token?“ filtert ein Klick auf ein Konto oder ein Gerät, ein zweiter Klick hebt den Filter auf. Solange ein Filter gilt, steht oben auf jeder Seite ein Pfad wie „← Übersicht / Gerät Laptop“ oder „← Sitzungen / Konto Firma“; der Pfeil bringt dich zur selben Seite ohne Filter. Auf der Seite eines Modells bringt dich der Pfeil oben zurück zu Modelle. Auf der Übersicht steht über der großen Zahl ein Namensschild für das Konto und eins für das Gerät.
- Unter Einstellungen → „Geräte & Konten“ verwaltest du alles an einer Stelle: Geräte umbenennen, neu koppeln und sperren, Konten umbenennen, und du siehst, welches Konto auf welchem Gerät lief. Fragen wie „Zusammenlegen?“ stehen dort oben unter „Zu klären“. Die eigenen Seiten für Geräte und Konten gibt es nicht mehr; alte Lesezeichen führen zum neuen Reiter. Dort gibst du deinen Claude-Konten auch Namen, die du wiedererkennst; mit diesen Namen erscheinen sie im Filter.
- Fährst du über ein Diagramm (auf dem Handy: antippen), erscheinen die Werte sofort in einem kleinen Kästchen, jetzt auch bei Tagesuhr, Nachdenken, Sitzungsdauer, Dauer und Größe und Token-Gebirge. Der langsame graue Hinweis des Browsers ist überall weg.
- Wählst du genau einen Tag, zeigt „Token pro Stunde“ den Tag in 24 Stunden statt einer einzigen Säule.
- Im Kalender wählst du oben „Tag“ oder „Zeitraum“: Ein Tag ist mit einem Klick gewählt, ein Zeitraum mit zwei; den Knopf „Anzeigen“ brauchst du nicht mehr. Der heutige Tag hat einen kleinen Punkt statt eines Rahmens. Darüber stehen als Reihe nur noch Heute, Gestern, 7 Tage, 30 Tage und Alles.
- Jede Seite der Auswertung beginnt gleich: oben eine kleine Zeile, darunter ein Satz mit den wichtigsten Zahlen, etwas kleiner als vorher. Neu ist der Satz auf Sitzungen („35 Sitzungen, meist 8,5 pro Woche.“) und Technik („87 % kamen aus dem Cache.“).
- Ist ein Filter gesetzt, stehen die Namensschilder für Konto und Gerät auf jeder Seite über dem Satz, nicht nur auf der Übersicht.
- Die Seite eines Modells ist in Zeit, Arbeitsweise und Verlauf gegliedert. Fährst du über den Wochenrhythmus, siehst du die Anfragen je Wochentag.
- Im Menü links heben sich Auswertung, Team und Persönlich deutlicher ab: hell und unterstrichen, die Einträge darunter leicht eingerückt.
- Oben auf der Seite eines Modells stehen vier Kacheln wie auf der Übersicht: Rekordtag, längste Antwort, Cache-Treffer und Rekord-Sitzung mit diesem Modell. Die Uhr zeigt die Anfragen nach Uhrzeit wie auf Technik, mit den vier stärksten Stunden als Bogen.
- Große Zahlen unter einer Million stehen kurz da, etwa „530,4 Tsd.“ statt „530.432“.
- Dauern stehen als Stunden und Minuten da, etwa „9 h 54 min“ statt „9,9 h“.
- Auf Sitzungen nimmt „Sitzungsdauer“ die ganze Breite ein.
- Auf Technik sieht „An welchen Tagen“ bei kurzen Zeiträumen aus wie ein Wandkalender: Montag bis Sonntag nebeneinander, große Felder mit der Tageszahl.
- Die Team-Übersicht endet mit „Token pro Tag“; die Liste der Mitglieder findest du unter Team → Mitglieder.
- Unter Einstellungen → Sicherheit → Sitzungen siehst du, in welchen Browsern du angemeldet bist, etwa „Firefox auf Linux“, wann sie zuletzt aktiv waren und seit wann sie angemeldet sind. Jeden außer dem, an dem du gerade sitzt, meldest du einzeln ab. Gespeichert werden dafür nur Browser und System als Name und die Zeit der letzten Aktivität; die Liste enthält keine IP-Adresse.
- Wer eingeladen ist oder einen Link zum Zurücksetzen bekommen hat, öffnet den Link im Browser, ohne Anmeldung: Die Seite nennt bei einer Einladung deine Notiz („Einladung für: Anna“), beim Zurücksetzen den Benutzernamen. Mit dem Code legt man dort sein Konto an oder wählt ein neues Passwort und ist danach gleich angemeldet. Ein Link, der nicht mehr gilt, zeigt „Dieser Link gilt nicht mehr. Bitte den Admin um einen neuen.“
- Auf der Anmeldeseite erklärt „Passwort vergessen?“, was zu tun ist: Mitglieder bitten den Admin um einen Link, der Admin nutzt den Notfall-Zugang.
- Unter Einstellungen → Allgemein ändert jedes Konto seinen eigenen Benutzernamen, mit dem aktuellen Passwort. Danach meldest du dich nur noch mit dem neuen Namen an; Zahlen, Geräte und Anmeldungen bleiben.

### Geändert

- Es gibt genau einen Admin. Hat deine Installation mehrere, bleibt beim Update der älteste aktive Admin, die anderen werden Mitglieder; ihre Passwörter bleiben. Den Admin kann niemand sperren, und über den Notfall-Zugang wird das gewählte Konto der einzige Admin.
- Deine Abzeichen (Nachteule, Wochenend-Coder, Serie, Milliarden-Tag) stehen jetzt unten auf der Übersicht statt auf der Seite eines Modells; verdiente leuchten golden. Fährst du über ein Abzeichen oder tippst es an, siehst du sofort, wofür es das Abzeichen gibt und, wenn du es hast, deinen Wert.
- Team → Mitglieder ist neu: Admin, Eingeladen, Mitglieder und Gesperrte stehen getrennt. Neue Mitglieder lädst du mit **„Einladen“** ein (statt „Hinzufügen“): Eine Notiz wie „Anna“ ist freiwillig, Benutzernamen und Passwort wählt die eingeladene Person selbst. Du bekommst einmal einen Link und einen Code mit 6 Ziffern; gib beide auf zwei verschiedenen Wegen weiter. Eine Einladung gilt 7 Tage, nach 5 falschen Codes nicht mehr; „Neuen Link erzeugen“ und „Zurückziehen“ stehen bei ihr. Statt „Neues Passwort“ gibt es **„Passwort zurücksetzen“**: Du bekommst ebenso Link und Code, das Mitglied wählt sein neues Passwort selbst (Link 24 Stunden gültig). Statt „Zum Admin machen …“ gibt es **„Admin-Rolle übergeben …“**: Nach Eingabe des Namens ist das Mitglied der Admin und du Mitglied. Ein Passwort für andere setzt du nicht mehr, und Konten legst du nicht mehr direkt an. „Alle Sitzungen beenden“ gibt es nicht mehr: Zurücksetzen und Sperren melden ohnehin überall ab.
- Die Seite Datenschutz sagt auch, was dein Server selbst speichert: IP-Adressen für Ratengrenze und Sicherheitsprotokoll, die Daten der Anmeldung, wie lange Nutzungsdaten bleiben, was zu Links zum Einladen und Zurücksetzen gespeichert wird (nur Prüfwerte, dazu die Notiz) und was der Admin von Mitgliedern sieht. Außerdem nennt sie die Zeilen zu API-Fehlern und dass der Block `usage` ganz gesendet wird.
- Schickt ein Gerät eine Uhrzeit, die nicht auf die Viertelstunde passt, laden nur die Seiten dieses Mitglieds langsamer, nicht mehr die von allen.
- Ist „Heute“ oder ein selbst gewählter Zeitraum leer, sagt die Übersicht „In diesem Zeitraum war es still.“ statt dich wie neu zu begrüßen.
- Hast du mehr als 2.000 Sitzungen im Zeitraum, zählt die Schlagzeile trotzdem alle; ein Hinweis sagt, dass die Diagramme die neuesten 2.000 zeigen. Auf „Technik“ gilt dasselbe für Störungen.
- Wechselst du Konto oder Gerät, verschwinden die alten Zahlen sofort, statt kurz unter dem neuen Namen zu stehen.
- „Letzte Woche gegen sonst“ auf der Sitzungsseite vergleicht nur ganze Wochen.
- Die Farben „Cache lesen“, „Eingabe“ und „Übrige“ sind kräftiger, damit sie sich besser vom Hintergrund abheben.
- Team → Mitglieder: Die Schlagzeile zählt nur aktive Konten; ein Fehler beim Entsperren erscheint rot.
- Auf „Technik“ heißt der Abschnitt „Grenzen“ jetzt „Limits und Ausfälle“.
- Neue Farben, jede mit einer Bedeutung: Grün ist tokenlore (Zeichen) und zeigt, was du angewählt hast. Türkis ist die Menge deiner Token, etwa in der Schlagzeile und bei „Woher kommen die Token?“. Bei den Token-Arten heißt warm frisch gerechnet (Ausgabe orange, Eingabe pfirsich) und kalt aus dem Cache (blau). Modelle sind violett, Rekorde golden, Fehler rot, Knöpfe schwarz bzw. im dunklen Modus weiß. Auf der Seite eines Modells ist alles in dessen Violett, der Cache auf „Technik“ in Eisblau. In den Schlagzeilen hat ein hervorgehobenes Wort die Farbe dessen, was es nennt; Uhrzeiten und Ähnliches sind einfach fett.
- Rekorde sind jetzt golden, damit sie auffallen: deine Rekord-Sitzung, dein Rekordtag, die längste Antwort eines Modells, die Sieger der Bestenlisten und deine Sitzungsrekorde. Die übrigen Zahlen in den Kacheln sind weiß.

## 0.5.0 – 2026-11-13

### Neu

- Der Server nimmt vom Plugin mehr Angaben je Anfrage an (etwa wie lange das Nachdenken dauerte, welches Plugin oder welcher Agent die Anfrage stellte und warum der Cache nicht griff) und hält API-Fehler wie erreichte Nutzungsgrenzen fest. Die Webseite zeigt sie nicht an.

### Geändert

- Seiten mit vielen Daten laden viel schneller: Bei einem Jahr Daten braucht die Übersicht über alles statt etwa 2 Sekunden nur noch eine Viertelsekunde, die Team-Übersicht statt 8 etwa 1,3 Sekunden. Dafür rechnet der Server Summen je Viertelstunde vor. Nach dem Update baut er sie beim Aufrufen der Seite und beim Liefern der Plugins nach und nach auf; bis sie fertig sind, stimmen alle Zahlen, die Seiten laden nur so langsam wie bisher. Die Datenbank wird dadurch etwa 8 % größer.
- Der Filter für Konto und Gerät lädt seine Listen nur noch einmal je Besuch.
- Aktualisiere den Server vor dem Plugin. Ein neueres Plugin hält bei einem älteren Server mit dem Liefern an, sobald es neue Angaben oder API-Fehler liefern will, und sagt dir, dass du den Server aktualisieren sollst; danach liefert es den Rest beim nächsten Abgleich nach.

## 0.4.0 – 2026-11-13

### Neu

- Stellst du einen Rechner aus einer Sicherung wieder her oder kopierst seinen Konfigurationsordner auf einen neuen Rechner, fragt das Plugin beim Koppeln, ob er das alte Gerät ist. Es empfiehlt eine Antwort und warnt, wenn das alte Gerät vor Kurzem noch geliefert hat. Bei „Ja“ wird das alte Gerät neu gekoppelt, seine Zahlen bleiben, und der andere Rechner liefert nicht mehr, bis du ihn neu koppelst. Bei „Nein“ wird es ein neues Gerät, und die Frage kommt nicht wieder. Bei „Später“ wird es ein neues Gerät, und die Geräteliste fragt dich, sobald du entscheiden willst.
- Die Geräteliste zeigt bei so einem Gerät den Hinweis mit Empfehlung und den Folgen je Antwort; für dieses Paar fragt sie nicht zusätzlich „Zusammenlegen?“.

### Doku

- Die Betriebsanleitung erklärt die Frage nach dem alten Gerät beim Koppeln und auf der Seite „Geräte“.

## 0.3.0 – 2026-11-09

### Neu

- Ein Rechner bleibt ein Gerät: Koppelst du einen Rechner neu, etwa nach dem Sperren oder nach einer Neuinstallation des Plugins, bekommt sein bisheriges Gerät einen neuen Schlüssel. Seine Zahlen bleiben, der alte Schlüssel wird gesperrt.
- Ein neu gekoppeltes Gerät behält seinen Namen, auch einen, den du auf der Webseite vergeben hast; nur `--name` beim Koppeln ersetzt ihn.
- Im Geräte-Detail holst du mit „Code für dieses Gerät“ einen Kopplungscode für genau dieses Gerät.
- Zeigen zwei Geräte dieselben abgeschlossenen Tage, fragt die Geräteliste „Zusammenlegen?“. Erst nach deiner Bestätigung werden sie ein Gerät; nichts zählt doppelt.
- Der Altbestand (Zahlen von vor der Kopplung) kommt auf jedem Server an und wird nachgeführt, wenn er wächst.
- Jede Anfrage und jede Sitzung zählt auf deinem Server nur einmal, auch wenn zwei Benutzer sie liefern: Sie gehört dem, der sie zuerst geliefert hat; auch neue Anfragen in dieser Sitzung zählen nur bei ihm. Gleiche Tage aus dem Altbestand, etwa von einem kopierten Rechner, zählen ebenfalls nur einmal.
- Lag etwas, das ein Gerät geliefert hat, schon bei einem anderen Benutzer oder Gerät, zeigt die Geräteliste beim Gerät einen Hinweis mit der Anzahl. Wer oder welches Gerät das ist, siehst du nicht; der Hinweis verrät nur, dass genau diese Anfrage oder genau diese Tageswerte schon anderswo auf deinem Server liegen. Legst du zwei Geräte zusammen, verschwindet der Hinweis für Tage, die nur beim jeweils anderen der beiden lagen.
- Dein Server nimmt nur noch Zahlen an, die das Plugin auf dem Rechner unterschrieben hat. Jede Anfrage liegt zuerst im Archiv des Rechners; löscht Claude Code dort alte Sitzungsdateien, gehen ihre Zahlen trotzdem nicht verloren.
- Ist das Plugin eines Geräts zu alt, zeigen Geräteliste und Gerät „Plugin veraltet“. Dein Server nimmt von diesem Gerät dann nichts an; die Zahlen warten auf dem Rechner und kommen nach dem Aktualisieren an.
- Ziehst du deinen Server samt Datenordner auf eine andere Adresse um, bleibt jeder Rechner nach dem Neukoppeln sein bisheriges Gerät.
- Beim Koppeln beweist das Plugin, dass es den geheimen Teil seines Signaturschlüssels hat. Wer nur einen Kopplungscode erwischt, kann so keinen fremden Schlüssel an ein Gerät hängen, und wer einen fremden Schlüssel nur kennt, kann damit kein Gerät aussperren. Ein mitgelesener Nachweis gilt nur für deinen Server und nur einmal, auch wenn dein Server denselben Code später wieder vergibt. Koppelt jemand sein Plugin aus Versehen mit einem falschen Server, kann dieser den Schlüssel bei dir an ein anderes Gerät hängen; das echte Gerät holt ihn mit erneutem Koppeln zurück, denn der neueste Nachweis gewinnt. Das Plugin auf dem Gerät, das seinen Schlüssel verloren hat, sagt das beim Sitzungsstart und nennt die Schritte zum Neukoppeln.
- Ein Gerät hat höchstens 32 Signaturschlüssel, auch nach dem Zusammenlegen. Der zuletzt gemeldete bleibt immer; kommen beim Koppeln oder Zusammenlegen mehr zusammen, vergisst dein Server die ältesten. Legst du sehr viele Geräte zusammen, kann ein älteres davon so seinen Schlüssel verlieren; es bekommt ihn mit erneutem Koppeln zurück.
- Dein Server weist Zeilen ab, die nicht genau so aussehen, wie das Plugin sie unterschreibt (etwa doppelte Felder).
- Die Systemseite zeigt, ob die PHP-Erweiterung `sodium` angeschaltet ist.
- Die Seite „Datenschutz“ zeigt, wie eine unterschriebene Zeile aussieht und was das Plugin auf dem Rechner aufhebt.

### Geändert

- Braucht die Plugin-Version mit Gerätekennung; ältere Plugins können nicht mehr koppeln.
- Konten lassen sich nicht mehr von Hand zuordnen. Anfragen ohne Konto stehen in der Zeile „Ohne Konto“ und zählen in allen Summen mit.
- **Hast du Version 0.2.0 installiert, musst du die Datenbank löschen und tokenlore neu einrichten.** Der Server stellt sie nicht selbst um. Nach dem Update erkennt er sie, ändert nichts an ihr und zeigt dir auf der Webseite die Schritte: Kopiere zuerst deinen Datenordner auf deinen Rechner, lösche dann im Datenordner die Datei `tokenlore-….sqlite` (und, falls vorhanden, die Dateien gleichen Namens mit `-wal` und `-shm` am Ende) und lade die Seite neu. Du richtest tokenlore dann neu ein wie beim ersten Mal; Konten, Geräte und Zahlen sind danach auf dem Server weg, in deiner Sicherung bleiben sie. Koppel deine Rechner neu, das Plugin schickt dabei alles aus seinem Archiv erneut. Bis dahin meldet Claude Code beim Koppeln und Liefern, dass die Datenbank von einer älteren Version stammt.
- **Braucht die PHP-Erweiterung `sodium`.** Fehlt sie, bricht die Einrichtung mit einer Anleitung ab: im Hoster-Menü unter „PHP-Einstellungen“ die Erweiterung `sodium` anschalten (in Plesk im Bereich „Erweiterungen“).
- Braucht die Plugin-Version mit Archiv. Ältere Plugins können weder koppeln noch liefern; aktualisiere das Plugin auf jedem Rechner und koppele ihn danach einmal neu.
- Dein Server speichert kein Projekt mehr zu einer Sitzung.

### Doku

- Die Betriebsanleitung nennt unter „Bekannte Grenzen“, dass auf gemietetem Webspace auch dein Hoster die Datenbankdatei und die Logs lesen kann.
- Die Betriebsanleitung erklärt Neukoppeln, Altbestand und Zusammenlegen.
- Die Seite „Datenschutz“ und die Betriebsanleitung sagen genauer, wann nach dem Ende einer Sitzung gesendet wird: höchstens alle 5 Minuten; kam der letzte Abgleich vor weniger als 5 Minuten, kommt die letzte Anfrage der Sitzung mit dem ersten Abgleich, der mindestens 5 Minuten nach ihr läuft. Dabei geht nichts verloren, und nichts zählt doppelt.
- Die Betriebsanleitung erklärt die Seite „Die Datenbank stammt von einer älteren Version“.
- Die Betriebsanleitung erklärt den Hinweis „… ältere Archivzeilen gehen nicht an den Server …“: Hält ein anderes Gerät einen früheren Signaturschlüssel eines Rechners, liefert der Rechner neue Zahlen weiter, nur die älteren Zeilen mit diesem Schlüssel nicht. Ist das andere Gerät derselbe Rechner, legst du beide auf der Seite „Geräte“ zusammen und koppelst das Gerät danach neu; dann gehen auch die älteren Zeilen mit.
- Die Betriebsanleitung erklärt das Archiv auf dem Rechner, „Plugin veraltet“, den Umzug des Servers und die Meldungen „Signaturschlüssel fehlt“ und „Dieser Ordner stammt von einem anderen Rechner“.

## 0.2.0 – 2026-10-25

### Neu

- Erste Veröffentlichung: Server in reinem PHP mit SQLite für normalen Webspace; Dateien hochladen, Einrichtung im Browser, ohne SSH, Docker oder Composer auf dem Server. Jede Version liegt mit eigenem Tag auf GitHub in [tokenlore/tokenlore-server](https://github.com/tokenlore/tokenlore-server), als ZIP („Source code (zip)“) oder per Git beim Hoster.
- Die Einrichtungsseite prüft PHP-Version, Erweiterungen, SQLite, Datenordner, Grenzwerte, HTTPS, Umschreibregeln und den Authorization-Header und nennt, was zu tun ist. Ist der Datenordner von außen abrufbar, lässt sie sich erst abschließen, wenn das behoben ist.
- Besitznachweis bei der Einrichtung: eine Datei `setup-code.txt` mit dem angezeigten Code im Datenordner. Ohne sie kann niemand das erste Konto anlegen, auch nicht, wer die Adresse vor dir findet.
- Betrieb ohne Umschreibregeln über `…/index.php`, auch im Unterordner.
- Datenannahme vom tokenlore-Plugin unter `/api/plugin/pair`, `/api/plugin/ingest` und `/api/plugin/ca`, streng geprüft nach dem Protokoll des Plugins.
- Webseite mit Übersicht, Modellen, Konten mit Zuordnung und Geräten; Kopplungscode mit fertigem Befehl `/tokenlore:connect …`, bei eigener CA mit Fingerabdruck.
- Mehrere Konten mit den Rollen Admin und Mitglied, Team-Statistik und Server-Einstellungen.
- Notfall-Zugang über eine Datei im Datenordner, wenn kein Admin mehr Zugang hat.
- Sicherheitsprotokoll für Admin-Aktionen, Server-Einstellungen und Notfall-Zugang.
- Automatische Sicherung der Datenbank vor jeder Umstellung.
- Betriebsanleitung in `docs/betrieb.md`, mit Anleitung für einen zusätzlichen Passwortschutz der Webseite (Basic-Auth), bei dem die Plugins weiter liefern können.
- `SECURITY.md`: wie du eine Sicherheitslücke vertraulich meldest.
- Lizenz MIT (`LICENSE`); Lizenzen der mitgelieferten Schrift und Bibliotheken in `THIRD_PARTY_NOTICES`.
