-- Initial schema of the SQLite database (matches Go migrations 0001-0004 plus additions for PHP).
--
-- Mapping of the PostgreSQL types:
--   timestamps (timestamptz)   -> INTEGER, Unix seconds; only requests.ts in Unix MILLISECONDS
--   date                       -> TEXT 'YYYY-MM-DD'
--   bytea -> BLOB, bigserial -> INTEGER PRIMARY KEY, jsonb -> TEXT (JSON), boolean -> INTEGER 0/1
-- Checks with regular expressions (e.g. users.username) are done by the PHP code, not the database.
-- The Go migration 0004 (delete all web sessions) is left out: the table is new and empty here.

create table users (
    id integer primary key,
    username text unique not null,
    pw_hash text not null,
    -- Key for device_sources.source (Devices\Pairing::storedSource); never leaves the server.
    source_salt blob not null,
    failed_logins integer not null default 0,
    locked_until integer,
    created_at integer not null default (cast(strftime('%s', 'now') as integer)),
    role text not null default 'member' check (role in ('admin', 'member')),
    disabled_at integer
);

create table web_sessions (
    token_hash blob primary key,
    user_id integer not null references users(id),
    csrf_token text not null,
    created_at integer not null default (cast(strftime('%s', 'now') as integer)),
    expires_at integer not null
);

-- autoincrement: the number of a deleted (merged) device is never reused.
create table devices (
    id integer primary key autoincrement,
    user_id integer not null references users(id),
    name text not null check (length(name) between 1 and 64),
    os text,
    arch text,
    tz text,
    plugin_version text,
    created_at integer not null default (cast(strftime('%s', 'now') as integer)),
    last_seen_at integer,
    revoked_at integer
);

-- revoked_reason: why the key is blocked ('repaired' = device paired again, 'revoked' = blocked in the
-- device view); empty while the key is valid. The data intake names the reason in the 401.
-- sign_public_key: public Ed25519 key (32 raw bytes) that the device reported when pairing with this key;
-- it stays on the blocked entry too. Empty if it already belonged to another device (sign_keys_refused).
create table device_keys (
    key_hash blob primary key,
    device_id integer not null references devices(id),
    created_at integer not null default (cast(strftime('%s', 'now') as integer)),
    revoked_at integer,
    revoked_reason text check (revoked_reason in ('repaired', 'revoked')),
    sign_public_key blob check (sign_public_key is null or (typeof(sign_public_key) = 'blob' and length(sign_public_key) = 32))
);
create index device_keys_sign_idx on device_keys (sign_public_key);

-- Earlier signing keys of a device (sign_public_keys_previous when pairing), 32 raw bytes. Together with
-- device_keys.sign_public_key these are all signing keys of the device (Devices::signKeys). A key belongs to
-- exactly one device; pairing checks this across both tables.
create table device_sign_keys (
    sign_public_key blob primary key check (typeof(sign_public_key) = 'blob' and length(sign_public_key) = 32),
    device_id integer not null references devices(id),
    created_at integer not null
);
create index device_sign_keys_device_idx on device_sign_keys (device_id);

-- Identifiers of the computers (device_source of the plugin, 64 hex characters) per user: pairing with a known
-- identifier matches the device it belongs to. A device can have several identifiers.
create table device_sources (
    user_id integer not null references users(id),
    source text not null check (length(source) = 64),
    device_id integer not null references devices(id),
    primary key (user_id, source)
);
create index device_sources_device_idx on device_sources (device_id);

create table pair_codes (
    id integer primary key,
    user_id integer not null references users(id),
    code_hash blob not null,
    expires_at integer not null,
    used_at integer,
    failed_attempts integer not null default 0,
    -- Empty: the code creates a new device or matches the device with this identifier; otherwise it pairs exactly this device again.
    device_id integer references devices(id)
);

create table accounts (
    user_id integer not null references users(id),
    account_id text not null,
    email text,
    display_name text,
    first_seen_at integer not null default (cast(strftime('%s', 'now') as integer)),
    primary key (user_id, account_id)
);

-- Each session is stored exactly once on the server, across all users: whoever delivers it first owns it.
create table sessions (
    user_id integer not null references users(id),
    session_id text not null,
    device_id integer,
    cc_version text,
    account_id text,
    flagged integer not null default 0,
    flag_reason text,
    primary key (session_id)
);
create index sessions_user_idx on sessions (user_id, session_id);

-- ts in Unix milliseconds (plausibility per second, sorting).
-- Each request is stored exactly once on the server, across all users: whoever delivers it first owns it.
-- z and s: the signed content line and its signature (Base64, 88 characters) unchanged, as delivered; the other
-- columns are read from exactly this z. A stored row is never replaced (a repeated delivery changes nothing).
create table requests (
    user_id integer not null references users(id),
    message_id text not null,
    request_id text not null default '',
    session_id text not null,
    device_id integer not null,
    ts integer not null,
    utc_offset_min integer not null,
    model text not null,
    input integer,
    output integer,
    cache_create integer,
    cache_read integer,
    cache_1h integer,
    cache_5m integer,
    thinking integer,
    web_search integer,
    web_fetch integer,
    stop_reason text,
    subagent integer,
    account_id text,
    extra text,
    z text not null,
    s text not null check (length(s) = 88),
    primary key (message_id, request_id)
);
create index requests_session_ts_idx on requests (user_id, session_id, ts);
-- Ownership of a session across all users (Store: other users' sessions).
create index requests_session_idx on requests (session_id);
create index requests_ts_idx on requests (user_id, ts);
create index requests_account_idx on requests (user_id, account_id);

create table request_tools (
    user_id integer not null references users(id),
    message_id text not null,
    request_id text not null,
    tool text not null,
    count integer not null,
    primary key (message_id, request_id, tool)
);

-- Signed history days per device: content line z and signature s unchanged, as delivered. Filled from:
-- legacy_model_days (per model from models) and legacy_activity_days (from activity). If a day comes again, the
-- stored row stays; when merging two devices, per day the row with the larger sum of tokens is kept as a whole
-- (Devices::merge), so that values and signature always belong to exactly one row.
create table legacy_day_lines (
    user_id integer not null references users(id),
    device_id integer not null,
    date text not null,
    z text not null,
    s text not null check (length(s) = 88),
    primary key (user_id, device_id, date)
);

create table legacy_model_days (
    user_id integer not null references users(id),
    device_id integer not null,
    date text not null,
    model text not null,
    tokens integer,
    -- 1: day fully calculated according to the plugin (complete_before of the row); never 0 again.
    complete integer not null default 0,
    primary key (user_id, device_id, date, model)
);
-- Same days from other devices (Store: rejecting the same legacy days).
create index legacy_model_days_date_idx on legacy_model_days (date, model);

create table legacy_activity_days (
    user_id integer not null references users(id),
    device_id integer not null,
    date text not null,
    messages integer,
    sessions integer,
    tool_calls integer,
    complete integer not null default 0,
    primary key (user_id, device_id, date)
);
create index legacy_activity_days_date_idx on legacy_activity_days (date);

-- What a device delivered but was already stored elsewhere: requests from another user (or in their session) and
-- rejected legacy days with the same values as on another device. Each request and each day counts once per
-- device, even if the plugin sends them again; first_at (Unix seconds) stays the first point in time.
-- Key: request with message_id and request_id (date and model ''), legacy_model with date and model,
-- legacy_activity with date (model ''); unused parts are ''.
-- Rejected days carry their own delivered values and their own completion (like legacy_model_days and
-- legacy_activity_days: per field the maximum, NULL does not replace a value, complete stays 1 once it is 1); the
-- merge hint compares them like stored days. For request the values stay NULL.
create table elsewhere_hits (
    device_id integer not null,
    kind text not null check (kind in ('request', 'legacy_model', 'legacy_activity')),
    date text not null default '',
    model text not null default '',
    message_id text not null default '',
    request_id text not null default '',
    tokens integer,
    messages integer,
    sessions integer,
    tool_calls integer,
    complete integer not null default 0,
    first_at integer not null,
    primary key (device_id, kind, date, model, message_id, request_id)
);

create table settings (
    user_id integer primary key references users(id),
    flag_per_second integer not null default 50,
    flag_per_minute integer not null default 500
);

-- Additions for PHP (no permanently running process, setup through the website).

-- Keys: public_url, trust_proxy ('0' | '1'), ca_pem, server_id.
create table server_settings (
    key text primary key,
    value text not null
);

-- server_id: identifier of this server (32 random bytes as 64 hex characters, lowercase) for GET /api/plugin/info; the plugin
-- derives device_source from it. It is created when the database is created (setup) and never changes, not even on
-- a move with the same database. The triggers prevent changing, replacing and deleting.
insert into server_settings (key, value) values ('server_id', lower(hex(randomblob(32))));
create trigger server_id_no_update before update on server_settings
when old.key = 'server_id' or new.key = 'server_id'
begin
    select raise(abort, 'server_id ist unveränderlich');
end;
create trigger server_id_no_delete before delete on server_settings
when old.key = 'server_id'
begin
    select raise(abort, 'server_id ist unveränderlich');
end;
create trigger server_id_no_insert before insert on server_settings
when new.key = 'server_id' and exists (select 1 from server_settings where key = 'server_id')
begin
    select raise(abort, 'server_id ist unveränderlich');
end;

-- Rate limits (formerly in the memory of the Go server): token bucket per key.
create table rate_limits (
    bucket text primary key,
    tokens real not null,
    updated_ms integer not null,
    -- Rate (tokens per ms) and burst of the last request: cleanup uses them to spot full buckets.
    per_ms real not null,
    burst integer not null
);
-- Cleanup (idle and upper bound) looks for the oldest entries.
create index rate_limits_updated_idx on rate_limits (updated_ms);

-- Lock per device so that the same device does not write two deliveries at the same time.
create table device_locks (
    device_id integer primary key,
    until_ms integer not null
);

-- One-time codes for resetting the administrator access.
create table recovery_codes (
    code_hash blob primary key,
    expires_at integer not null
);

-- State of the migrations; the Migrator keeps the row up to date (exactly one).
create table schema_version (
    version integer not null
);

-- Daily values per user, device, local day and model.
--
-- Legacy data (legacy_model_days, from stats-cache.json) is deliberately NEVER summed
-- with individual requests. Measurement from 24.10.2026: stats-cache counts every
-- line without deduplication; on 8 of 8 days the value matched exactly the
-- sum of all lines across all four token fields, i.e. 2 to 3 times too much.
-- The counting method and model names are not comparable with the individual requests.
-- That is why legacy rows only appear for (user, device, day) without
-- any request (regardless of model) and carry source = 'legacy'.
-- The interface may only show legacy values with a label.
-- Local day of a request: seconds since 1970 plus the device's time zone offset.
create view daily_model_usage as
select r.user_id,
       r.device_id,
       date(r.ts / 1000 + r.utc_offset_min * 60, 'unixepoch') as local_date,
       r.model,
       count(*) as requests,
       sum(r.input) as input,
       sum(r.output) as output,
       sum(r.cache_create) as cache_create,
       sum(r.cache_read) as cache_read,
       'requests' as source
from requests r
group by r.user_id, r.device_id,
         date(r.ts / 1000 + r.utc_offset_min * 60, 'unixepoch'),
         r.model
union all
select l.user_id,
       l.device_id,
       l.date as local_date,
       l.model,
       null as requests,
       null as input,
       null as output,
       null as cache_create,
       l.tokens as cache_read,
       'legacy' as source
from legacy_model_days l
where not exists (
    select 1 from requests r
    where r.user_id = l.user_id
      and r.device_id = l.device_id
      and date(r.ts / 1000 + r.utc_offset_min * 60, 'unixepoch') = l.date
);
