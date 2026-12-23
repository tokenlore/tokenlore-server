-- Switch "Team overview" per account: 1 means the member sees the team page with the figures of all accounts (only
-- read-only, via /api/team/*). Every existing and every new account starts with 0 (off); only the admin switches it
-- (Team\TeamView). For the admin the value does not count, they always see the team page; blocked accounts keep
-- their value until they are unblocked.
alter table users add column team_view integer not null default 0 check (team_view in (0, 1));
