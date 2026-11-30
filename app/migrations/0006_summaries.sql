-- Summen für die Auswertung (Stats\Summaries): ein schneller Abzug aus requests und request_tools, nie die Quelle.
-- Gefüllt werden sie nicht hier, sondern stückweise beim Auswerten und Liefern (Summaries::advance); bis sie fertig
-- sind, rechnet die Auswertung aus requests. Eine neue Kennzahl ist eine neue Spalte und ein neuer Stand
-- Summaries::VERSION; die Summen werden dann von selbst neu berechnet.
--
-- Körnung: Viertelstunde (q = ts / 900000, UTC), dazu je Zeile der Versatz der Arbeit (off = utc_offset_min) und die
-- Filter (Modell, Gerät, Konto) und die Sitzung. Mehrere Zeilen mit gleichem Schlüssel sind erlaubt (etwa nach dem
-- Zusammenlegen von Geräten); jede Abfrage summiert über die Zeilen.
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

-- Offene Aufteilungen je Viertelstunde und Filter: kind 'stop' (Ausgang, label NULL ohne Angabe), 'agent' (benannter
-- Agent, plugin = größtes attribution_plugin), 'miss' (Grund eines Fehlgriffs), 'tool' (Werkzeug, cnt = Aufrufe).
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

-- Stand der Summen (genau eine Zeile). version: Summaries::VERSION der Summen (0: neu berechnen); ready: alle Anfragen
-- bis watermark (rowid) eingerechnet; sonst läuft die Berechnung, zuletzt fertig bis Nutzer cursor_user, Viertelstunde
-- cursor_q (ausschließlich).
create table summary_state (
    id integer primary key check (id = 1),
    version integer not null,
    ready integer not null,
    cursor_user integer not null,
    cursor_q integer not null,
    watermark integer not null
);
insert into summary_state (id, version, ready, cursor_user, cursor_q, watermark) values (1, 0, 0, 0, 0, 0);

-- Anfragen mit einem Versatz, der kein Vielfaches von 15 Minuten ist (keine echte Zeitzone hat einen): Für deren Nutzer
-- rechnen die Auswertungen aus requests. Der Index enthält nur solche Zeilen und bleibt deshalb praktisch leer.
create index requests_odd_offset_idx on requests (user_id) where utc_offset_min % 15 <> 0;

-- Nachdenk-Punkte lesen nur Anfragen mit Nachdenkzeit, in Zeitfolge; der Index deckt die Abfrage samt Filtern ab.
create index requests_thinking_idx on requests (user_id, ts, message_id, thinking_duration_ms, thinking, output, model, device_id, account_id)
    where thinking_duration_ms is not null;
