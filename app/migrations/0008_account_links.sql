-- Links for inviting and resetting (Team\Links). The admin no longer creates a password or an account: they generate
-- a link with a code of 6 digits; whoever has both chooses the name (invite) and password themselves.
--
-- Only check values are stored: token_hash = sha256(token), code_hash = HMAC-SHA256(code, key token). Without the
-- token the code cannot be brute-forced from the database. The server deletes redeemed entries immediately,
-- ones that became invalid 7 days after they became invalid (at the next matching call, without cron).
--
-- autoincrement: the ID of a deleted link is never reused (the admin page refers to links by ID).
-- kind 'invite': user_id empty, note the admin's optional note (only for them and the link page).
-- kind 'reset': user_id the account, at most one entry per account (a new link replaces the old one).
-- ended_at/ended_reason: when and why the link became invalid before its expiry (withdrawn, too many wrong
-- codes); an expired link has both empty and counts as invalid from expires_at on.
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

-- When a reset link was last redeemed for this account (members page); survives the deletion of the
-- link.
alter table users add column password_reset_at integer;
