-- Replaces the three triggers that protect server_settings.server_id so that their error message is English
-- (it can end up in the host's error log after a 500). Same conditions as in 0001_init.sql; only the message changes.
drop trigger server_id_no_update;
drop trigger server_id_no_delete;
drop trigger server_id_no_insert;
create trigger server_id_no_update before update on server_settings
when old.key = 'server_id' or new.key = 'server_id'
begin
    select raise(abort, 'server_id is immutable');
end;
create trigger server_id_no_delete before delete on server_settings
when old.key = 'server_id'
begin
    select raise(abort, 'server_id is immutable');
end;
create trigger server_id_no_insert before insert on server_settings
when new.key = 'server_id' and exists (select 1 from server_settings where key = 'server_id')
begin
    select raise(abort, 'server_id is immutable');
end;
