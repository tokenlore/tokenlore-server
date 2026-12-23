-- Totals for the analysis (Stats\Summaries): a quick extract from requests and request_tools, never the source.
-- They are not filled here, but step by step with each analysis and delivery (Summaries::advance); until they are
-- finished, the analysis computes from requests. A new metric is a new column and a new state
-- Summaries::VERSION; the totals are then recalculated by themselves.
--
-- Granularity: quarter hour (q = ts / 900000, UTC), plus per row the UTC offset of the work (off = utc_offset_min) and the
-- filters (model, device, account) and the session. Several rows with the same key are allowed (for example after
-- merging devices); every query sums over the rows.
create table sum_requests (
    user_id integer not null,
    q integer not null,
    off integer not null,
    model text not null,
    device_id integer not null,
    account_id text,
    session_id text not null,
    n integer not null,
    i integer not null,
    o integer not null,
    cc integer not null,
    cr integer not null,
    c1h integer not null,
    c5m integer not null,
    th integer not null,
    sub integer not null,
    n_think integer not null,
    misses integer not null,
    n_plugin integer not null,
    t_plugin integer not null,
    n_agent integer not null,
    t_agent integer not null,
    n_sub integer not null,
    t_sub integer not null,
    first_ts integer not null,
    last_ts integer not null,
    max_o integer not null,
    max_o_ts integer not null
);
create index sum_requests_q_idx on sum_requests (user_id, q);

-- Open breakdowns per quarter hour and filters: kind 'stop' (outcome, label NULL if not given), 'agent' (named
-- agent, plugin = largest attribution_plugin), 'miss' (reason for a miss), 'tool' (tool, cnt = calls).
create table sum_labels (
    user_id integer not null,
    q integer not null,
    model text not null,
    device_id integer not null,
    account_id text,
    kind text not null,
    label text,
    plugin text,
    n integer not null,
    t integer not null,
    cnt integer not null
);
create index sum_labels_q_idx on sum_labels (user_id, kind, q);

-- State of the totals (exactly one row). version: Summaries::VERSION of the totals (0: recalculate); ready: all requests
-- up to watermark (rowid) included; otherwise the calculation is running, done up to user cursor_user, quarter hour
-- cursor_q (exclusive).
create table summary_state (
    id integer primary key check (id = 1),
    version integer not null,
    ready integer not null,
    cursor_user integer not null,
    cursor_q integer not null,
    watermark integer not null
);
insert into summary_state (id, version, ready, cursor_user, cursor_q, watermark) values (1, 0, 0, 0, 0, 0);

-- Requests with an offset that is not a multiple of 15 minutes (no real time zone has one): for their users
-- the analyses compute from requests. The index contains only such rows and therefore stays practically empty.
create index requests_odd_offset_idx on requests (user_id) where utc_offset_min % 15 <> 0;

-- Thinking points read only requests with thinking time, in time order; the index covers the query including filters.
create index requests_thinking_idx on requests (user_id, ts, message_id, thinking_duration_ms, thinking, output, model, device_id, account_id)
    where thinking_duration_ms is not null;
