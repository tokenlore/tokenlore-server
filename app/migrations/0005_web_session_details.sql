-- Liste der Web-Anmeldungen unter Einstellungen → Sicherheit → Sitzungen.
-- public_id: zufällige Kennung (32 Hex) für Liste und Einzel-Abmelden; der Token-Hash verlässt den Server nie.
-- ua_browser, ua_system: Browser und System wie „Firefox“ und „Linux“, beim Anmelden aus dem User-Agent gelesen
-- (UserAgent::describe, nur Namen aus einer festen Liste); der User-Agent selbst und die IP werden nicht gespeichert.
-- Leer: unbekannt, auch bei Sitzungen von vor dieser Umstellung.
-- last_seen_at: zuletzt aktiv (Unix-Sekunden), höchstens alle paar Minuten nachgetragen; alte Sitzungen starten mit created_at.
alter table web_sessions add column public_id text;
alter table web_sessions add column ua_browser text not null default '';
alter table web_sessions add column ua_system text not null default '';
alter table web_sessions add column last_seen_at integer;
update web_sessions set public_id = lower(hex(randomblob(16))), last_seen_at = created_at;
create unique index web_sessions_public_id on web_sessions (public_id);
