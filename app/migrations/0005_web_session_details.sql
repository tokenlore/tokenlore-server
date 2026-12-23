-- List of web sign-ins under Settings -> Security -> Sessions.
-- public_id: random identifier (32 hex) for the list and single sign-out; the token hash never leaves the server.
-- ua_browser, ua_system: browser and system like "Firefox" and "Linux", read from the user agent at sign-in
-- (UserAgent::describe, only names from a fixed list); the user agent itself and the IP are not stored.
-- Empty: unknown, also for sessions from before this migration.
-- last_seen_at: last active (Unix seconds), recorded at most every few minutes; old sessions start with created_at.
alter table web_sessions add column public_id text;
alter table web_sessions add column ua_browser text not null default '';
alter table web_sessions add column ua_system text not null default '';
alter table web_sessions add column last_seen_at integer;
update web_sessions set public_id = lower(hex(randomblob(16))), last_seen_at = created_at;
create unique index web_sessions_public_id on web_sessions (public_id);
