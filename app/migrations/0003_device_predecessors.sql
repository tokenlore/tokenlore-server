-- Predecessors when pairing (protocol/doc.md, "Pairing", "Predecessor"). A pair per user: according to
-- predecessor_source, device device_id (B, the paired computer) comes from device predecessor_id (A). Devices\Pairing::redeem creates the
-- entry with the answer `new` (state 'rejected': never ask again, and do not suggest merging either) or
-- `later` (state 'open': the website asks). The answer `same` does not create a B and needs no entry.
-- Only the pair of devices is stored, never predecessor_source. A deleted device takes its pairs with it
-- (on delete cascade); Devices::merge first attaches the pairs of the given-up device to the receiving one.
-- sign_key_match: when pairing B, one of the sent signing keys belonged to A (info for the question on the
-- website; afterwards B has the key, A no longer, and the comparison could not be repeated).
create table device_predecessors (
    user_id integer not null references users(id),
    device_id integer not null references devices(id) on delete cascade,
    predecessor_id integer not null references devices(id) on delete cascade,
    state text not null check (state in ('open', 'rejected')),
    created_at integer not null,
    sign_key_match integer not null default 0 check (sign_key_match in (0, 1)),
    primary key (device_id, predecessor_id),
    check (device_id <> predecessor_id)
);
create index device_predecessors_predecessor_idx on device_predecessors (predecessor_id);
