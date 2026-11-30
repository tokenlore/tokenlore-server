-- Genau ein Admin je Installation; alle anderen Konten sind Mitglieder.
--
-- Hat die Datenbank mehrere Admins, bleibt der älteste aktive (created_at, bei Gleichstand die kleinste ID); gibt es
-- keinen aktiven, der älteste gesperrte. Alle anderen werden Mitglieder, auch gesperrte: Entsperren macht so nie einen
-- zweiten Admin. Passwörter und alles andere bleiben.
update users set role = 'member'
where role = 'admin'
  and id <> (select id from users where role = 'admin' order by disabled_at is not null, created_at, id limit 1);

-- Die Datenbank selbst sichert „höchstens einer“: ein zweiter Admin scheitert an diesem Index (UNIQUE constraint
-- failed: users.role). Wer die Rolle wechselt (Team\Members::transfer, Setup\Recovery::finish), stuft deshalb in
-- derselben Transaktion erst den bisherigen Admin herab und dann den neuen hoch.
create unique index users_one_admin on users (role) where role = 'admin';
