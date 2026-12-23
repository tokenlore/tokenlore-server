-- E-mail addresses on accounts (Email\Addresses) and codes by mail (Email\Codes, Email\CodeQuota).
--
-- users.email: the address of the account, where codes and notices go; confirmed (email_confirmed = 1) by a code from
-- the mail, or set by the admin and not yet confirmed (0). Unique without regard to upper and lower
-- case (only ASCII addresses, Mail\Message::validAddress; collate nocase is enough for that).
-- users.email_pending: the user's own new address to which a code is on the way; until it is typed in, email still applies.
-- Not unique: an address counts as taken only once it is in email (checked when confirming, enforced by the index).
alter table users add column email text;
alter table users add column email_confirmed integer not null default 0 check (email_confirmed in (0, 1));
alter table users add column email_pending text;
create unique index users_email on users (email collate nocase) where email is not null;

-- Codes of 8 characters (Email\Codes). Only the check value HMAC-SHA256(code, salt) with a random salt per
-- code is stored. At most one code per account and purpose: a new one replaces the old. The server deletes redeemed
-- ones immediately, expired and used-up ones (failed_attempts at the limit) at the next issuing, redeeming or blocking
-- of the account. purpose 'confirm': confirm address; 'reset': password forgotten.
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

-- Sent code mails for the limits (Email\CodeQuota): per account and purpose, plus for the whole server. A slot
-- is reserved before sending and released again if sending fails. Entries older than a day are deleted by the
-- server at the next reservation.
create table code_mails (
    id integer primary key,
    user_id integer references users(id),
    purpose text not null check (purpose in ('confirm', 'reset')),
    sent_at integer not null
);
create index code_mails_sent on code_mails (sent_at);
create index code_mails_user on code_mails (user_id, purpose, sent_at);
