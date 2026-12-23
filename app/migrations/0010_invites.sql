-- Invitations by mail (Team\Links) instead of links with a code (0008). The admin only enters address and language; the server
-- sends the link to that address. Whoever opens it chooses name and password; the account gets the address confirmed.
-- Resetting by link no longer exists (instead "Passwort vergessen?" with a code by mail, Email\Codes).
--
-- All old links (invitations and resets, open or no longer valid) are gone: they carried a code that
-- no longer exists, and invitations had no address. users.password_reset_at stays.
--
-- Only token_hash = sha256(token) is stored; the token is only in the mail. The server deletes redeemed invitations
-- immediately, ones that became invalid 7 days after they became invalid (at the next matching call, without cron).
--
-- autoincrement: the ID of a deleted invitation is never reused (the admin page refers to it by ID).
-- lang: language of the mail, also for "Erneut senden".
-- ended_at/ended_reason: when and why the invitation became invalid before its expiry (withdrawn; address
-- meanwhile assigned to an account); an expired one has both empty and counts as invalid from expires_at on.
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
-- At most one invitation per address (ignoring upper/lower case): a new one replaces one that became invalid;
-- while one is still open, Team\Links::invite rejects a new one.
create unique index account_links_email on account_links (email collate nocase);
