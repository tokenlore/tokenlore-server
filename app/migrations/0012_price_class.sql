-- Totals for the costs and the web search (Stats\Costs, Stats\Tech). The columns are filled by
-- Stats\Summaries: its new state discards the totals after this migration and recomputes them in chunks.
--
-- price_class: what determines the price besides model and day (fast mode, US processing, batch, large request), as bits
-- from Stats\Prices; part of the key of the row, 0 for ordinary requests. Amounts are stored nowhere.
alter table sum_requests add column price_class integer not null default 0;
-- Web searches and fetched pages: calls of WebSearch and WebFetch plus those reported in usage.
alter table sum_requests add column searches integer not null default 0;
alter table sum_requests add column fetches integer not null default 0;
-- What cache_1h has beyond cache_create per request; not 0 only for contradictory values.
alter table sum_requests add column cache_1h_over integer not null default 0;
