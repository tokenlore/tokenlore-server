-- E-Mail-Adressen an Konten (Email\Addresses) und Codes per Mail (Email\Codes, Email\CodeQuota).
--
-- users.email: die Adresse des Kontos, an die Codes und Hinweise gehen; bestätigt (email_confirmed = 1) per Code aus
-- der Mail, oder vom Admin gesetzt und noch nicht bestätigt (0). Eindeutig ohne Rücksicht auf Groß- und
-- Kleinschreibung (nur ASCII-Adressen, Mail\Message::validAddress; collate nocase reicht dafür).
-- users.email_pending: eine neue eigene Adresse, an die ein Code unterwegs ist; bis zum Eintippen gilt email weiter.
-- Nicht eindeutig: Vergeben ist eine Adresse erst als email (geprüft beim Bestätigen, gesichert vom Index).
alter table users add column email text;
alter table users add column email_confirmed integer not null default 0 check (email_confirmed in (0, 1));
alter table users add column email_pending text;
create unique index users_email on users (email collate nocase) where email is not null;

-- Codes aus 8 Zeichen (Email\Codes). Gespeichert ist nur der Prüfwert HMAC-SHA256(Code, salt) mit zufälligem Salz je
-- Code. Höchstens ein Code je Konto und Zweck: ein neuer ersetzt den alten. Eingelöste löscht der Server sofort,
-- abgelaufene und verbrauchte (failed_attempts am Limit) beim nächsten Ausstellen, Einlösen oder Sperren des Kontos.
-- purpose 'confirm': Adresse bestätigen; 'reset': Passwort vergessen.
create table account_codes (
    id integer primary key,
    user_id integer not null references users(id),
    purpose text not null check (purpose in ('confirm', 'reset')),
    code_hash blob not null,
    salt blob not null,
    created_at integer not null,
    expires_at integer not null,
    failed_attempts integer not null default 0
);
create unique index account_codes_one on account_codes (user_id, purpose);

-- Verschickte Code-Mails für die Grenzen (Email\CodeQuota): je Konto und Zweck, dazu für den ganzen Server. Ein Platz
-- wird vor dem Versand belegt und bei gescheitertem Versand wieder freigegeben. Einträge älter als ein Tag löscht der
-- Server beim nächsten Belegen.
create table code_mails (
    id integer primary key,
    user_id integer references users(id),
    purpose text not null check (purpose in ('confirm', 'reset')),
    sent_at integer not null
);
create index code_mails_sent on code_mails (sent_at);
create index code_mails_user on code_mails (user_id, purpose, sent_at);
