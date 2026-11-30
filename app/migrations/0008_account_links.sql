-- Links zum Einladen und Zurücksetzen (Team\Links). Der Admin legt kein Passwort und kein Konto mehr an: Er erzeugt
-- einen Link mit einem Code aus 6 Ziffern; wer beides hat, wählt selbst Namen (Einladung) und Passwort.
--
-- Gespeichert sind nur Prüfwerte: token_hash = sha256(Token), code_hash = HMAC-SHA256(Code, Schlüssel Token). Ohne das
-- Token lässt sich der Code aus der Datenbank nicht durchprobieren. Eingelöste Einträge löscht der Server sofort,
-- ungültig gewordene 7 Tage nach dem Ungültigwerden (beim nächsten passenden Aufruf, ohne Cron).
--
-- autoincrement: Die ID eines gelöschten Links wird nie neu vergeben (die Seite des Admins nennt Links per ID).
-- kind 'invite': user_id leer, note die freiwillige Notiz des Admins (nur für ihn und die Seite des Links).
-- kind 'reset': user_id das Konto, höchstens ein Eintrag je Konto (ein neuer Link ersetzt den alten).
-- ended_at/ended_reason: wann und warum der Link vor seinem Ablauf ungültig wurde (zurückgezogen, zu viele falsche
-- Codes); ein abgelaufener Link hat beides leer und gilt ab expires_at als ungültig.
create table account_links (
    id integer primary key autoincrement,
    kind text not null check (kind in ('invite', 'reset')),
    token_hash blob not null unique,
    code_hash blob not null,
    user_id integer references users(id),
    note text,
    created_by integer references users(id),
    created_at integer not null,
    expires_at integer not null,
    failed_attempts integer not null default 0,
    ended_at integer,
    ended_reason text check (ended_reason in ('revoked', 'failures')),
    check ((kind = 'invite') = (user_id is null)),
    check (kind = 'invite' or note is null),
    check ((ended_at is null) = (ended_reason is null))
);
create unique index account_links_one_reset on account_links (user_id) where kind = 'reset';

-- Wann zuletzt ein Link zum Zurücksetzen für dieses Konto eingelöst wurde (Seite Mitglieder); überlebt das Löschen des
-- Links.
alter table users add column password_reset_at integer;
