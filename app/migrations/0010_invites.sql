-- Einladungen per Mail (Team\Links) statt Links mit Code (0008). Der Admin gibt nur Adresse und Sprache ein; der Server
-- schickt den Link an diese Adresse. Wer ihn öffnet, wählt Namen und Passwort; das Konto bekommt die Adresse bestätigt.
-- Zurücksetzen per Link gibt es nicht mehr (dafür „Passwort vergessen?“ mit Code per Mail, Email\Codes).
--
-- Alle alten Links (Einladungen und Zurücksetzen, offen oder ungültig geworden) entfallen: Sie trugen einen Code, den
-- es nicht mehr gibt, und Einladungen hatten keine Adresse. users.password_reset_at bleibt.
--
-- Gespeichert ist nur token_hash = sha256(Token); das Token steht nur in der Mail. Eingelöste Einladungen löscht der
-- Server sofort, ungültig gewordene 7 Tage nach dem Ungültigwerden (beim nächsten passenden Aufruf, ohne Cron).
--
-- autoincrement: Die ID einer gelöschten Einladung wird nie neu vergeben (die Seite des Admins nennt sie per ID).
-- lang: Sprache der Mail, auch für „Erneut senden“.
-- ended_at/ended_reason: wann und warum die Einladung vor ihrem Ablauf ungültig wurde (zurückgezogen; Adresse
-- inzwischen an ein Konto vergeben); eine abgelaufene hat beides leer und gilt ab expires_at als ungültig.
drop table account_links;
create table account_links (
    id integer primary key autoincrement,
    token_hash blob not null unique,
    email text not null,
    lang text not null check (lang in ('de', 'en')),
    created_by integer references users(id),
    created_at integer not null,
    expires_at integer not null,
    ended_at integer,
    ended_reason text check (ended_reason in ('revoked', 'taken')),
    check ((ended_at is null) = (ended_reason is null))
);
-- Höchstens eine Einladung je Adresse (ohne Groß/Klein): eine neue ersetzt eine ungültig gewordene, eine offene lehnt
-- Team\Links::invite ab.
create unique index account_links_email on account_links (email collate nocase);
