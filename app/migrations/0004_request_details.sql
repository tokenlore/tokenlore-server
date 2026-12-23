-- Feature request_details (protocol/doc.md, "Content line: request", "Content line: error", "Server ID").
-- New values of a request, read from its line z; NULL when the line does not have the field (also for all
-- requests from before this migration).
alter table requests add column prompt_cache_requested text;
alter table requests add column tool_input_stream_ms integer;
alter table requests add column thinking_duration_ms integer;
alter table requests add column attribution_plugin text;
alter table requests add column attribution_agent text;
alter table requests add column cache_miss_reason text;

-- Error lines (kind error): per API error the signed line z and its signature s unchanged, as delivered, and
-- the values read from it (missing ones NULL; account_id NULL instead of empty). As with requests: unique across all
-- users, whoever delivers first owns them, a stored row is never replaced. ts in Unix milliseconds.
create table request_errors (
    user_id integer not null references users(id),
    message_id text not null,
    request_id text not null default '',
    session_id text not null,
    device_id integer not null,
    ts integer not null,
    utc_offset_min integer not null,
    subagent integer not null,
    account_id text,
    api_error_status integer,
    error text,
    rate_limit_type text,
    limit_status text,
    overage_status text,
    is_using_overage integer,
    resets_at integer,
    z text not null,
    s text not null check (length(s) = 88),
    primary key (message_id, request_id)
);
