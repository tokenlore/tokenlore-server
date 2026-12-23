-- Accepted proof of possession when pairing (finding Z9, decision Z9 a). A proof only signs prefix, server_id
-- and code; if the server reissued a used code, an old proof would be valid again. That is why
-- Devices\Pairing::redeem remembers every accepted proof as a fingerprint (SHA-256 over signing key and code, raw,
-- 32 bytes; server_id is fixed per server) and rejects a repeat. Entries are never deleted: after
-- deletion the proof would be valid again. At most one entry per successful pairing.
create table pair_proofs (
    fingerprint blob primary key check (typeof(fingerprint) = 'blob' and length(fingerprint) = 32),
    used_at integer not null
);
