-- Exactly one admin per installation; all other accounts are members.
--
-- If the database has several admins, the oldest active one stays (created_at, on a tie the smallest ID); if there is
-- no active one, the oldest blocked one. All others become members, including blocked ones: unblocking thus never makes
-- a second admin. Passwords and everything else stay.
update users set role = 'member'
where role = 'admin'
  and id <> (select id from users where role = 'admin' order by disabled_at is not null, created_at, id limit 1);

-- The database itself enforces "at most one": a second admin fails on this index (UNIQUE constraint
-- failed: users.role). Whoever changes the role (Team\Members::transfer, Setup\Recovery::finish) therefore in
-- the same transaction first demotes the current admin and then promotes the new one.
create unique index users_one_admin on users (role) where role = 'admin';
