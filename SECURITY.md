# Sicherheit

## Unterstützte Versionen

Sicherheitskorrekturen gibt es nur für die jeweils neueste Version (der neueste Tag bzw. der Zweig `main`). Halte deine
Installation deshalb aktuell; wie, steht in [docs/betrieb.md](docs/betrieb.md#5-updates). <!-- doku-ok: Ziel liegt im veröffentlichten Stand -->

## Eine Lücke melden

Bitte melde Sicherheitslücken **nicht** in einem öffentlichen Issue, sondern vertraulich über GitHub: Reiter
„Security“ dieses Repos, „Report a vulnerability“. Nur die Betreuer des Projekts sehen die Meldung.

Hilfreich sind:

- betroffene Version (Datei `VERSION`) und PHP-Version,
- Webserver (Apache, nginx, Hoster),
- die Schritte, mit denen sich die Lücke nachstellen lässt, und was ein Angreifer damit erreicht.

Du bekommst eine Rückmeldung, sobald die Meldung gesichtet ist. Ist die Lücke bestätigt, erscheint die Korrektur als
neue Version; im [CHANGELOG](CHANGELOG.md) steht dann, was zu tun ist.

## Was in den Bereich fällt

- der Server in diesem Repo: PHP-Code, `.htaccess`, die mitgelieferte Webseite,
- die Annahme der Daten vom Plugin (`/api/plugin/…`) und die Betriebsanleitung, soweit sie zu unsicheren Einstellungen
  rät.

Lücken im Plugin selbst meldest du im Repo [tokenlore/tokenlore](https://github.com/tokenlore/tokenlore). Fehler in
PHP, im Webserver oder beim Hoster gehören zu deren Betreibern.

## Was über Anmeldungen gespeichert wird

Je Anmeldung auf der Webseite speichert der Server den Namen von Browser und System (etwa „Firefox“ und „Linux“) und
wann sie zuletzt aktiv war, damit du sie unter Einstellungen → Sicherheit wiedererkennst; dort keine IP-Adresse und
nicht den vollständigen User-Agent. Das Sicherheitsprotokoll im Fehlerprotokoll des Servers vermerkt die IP-Adresse
und die Nummer des Kontos bei Anmeldung, Abmeldung, Passwort- und Namenswechsel, Koppeln, abgewiesenen Lieferungen,
Aktionen an Geräten, jeder Admin-Aktion (auch Einladen, Links zum Zurücksetzen, Übergabe der Admin-Rolle) und beim
Einlösen eines Links oder einem falschen Code dazu; Benutzernamen, Notizen, Links und Codes stehen dort nie. Für die
Ratengrenze merkt sich der Server die IP-Adresse (bei IPv6 nur den vorderen Teil) für einige Minuten.

## Was zu Links gespeichert wird

Links zum Einladen und Zurücksetzen bestehen aus einem langen Zufallswert im Link und einem Code mit 6 Ziffern. Der
Server speichert davon nur Prüfwerte, nie Link oder Code selbst: den Link als SHA-256, den Code als HMAC-SHA256 mit dem
Link als Schlüssel. Link und Code stehen nur einmal in der Antwort an den Admin. Dazu speichert er Art, Ablauf, Zahl der
falschen Codes, wer den Link angelegt hat, bei einer Einladung die freiwillige Notiz des Admins und beim Zurücksetzen
das Konto. Der Link steht im Teil der Adresse hinter `#` und geht nur im Rumpf einer Anfrage an den Server, damit er
nicht in den Protokollen des Webservers landet. Ein eingelöster Link wird sofort gelöscht, samt Notiz; ein abgelaufener,
verbrauchter oder zurückgezogener 7 Tage nach dem Ungültigwerden. Am Konto bleibt nur der Zeitpunkt, wann zuletzt ein
Passwort zurückgesetzt wurde.

## Was tokenlore bewusst nicht leistet

Die [Bekannten Grenzen](docs/betrieb.md#8-bekannte-grenzen) in der Betriebsanleitung (etwa: wer den Server betreibt, <!-- doku-ok: Ziel liegt im veröffentlichten Stand -->
sieht alle Zahlen) sind keine Lücken, sondern beschriebene Eigenschaften.
