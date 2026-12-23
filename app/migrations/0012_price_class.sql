-- Summen für die Kosten und die Websuche (Stats\Costs, Stats\Tech). Gefüllt werden die Spalten von
-- Stats\Summaries: Deren neuer Stand verwirft die Summen nach dieser Umstellung und rechnet sie stückweise neu.
--
-- price_class: was den Preis neben Modell und Tag bestimmt (Fast-Modus, US-Verarbeitung, Batch, große Anfrage), als Bits
-- aus Stats\Prices; Teil des Schlüssels der Zeile, bei gewöhnlichen Anfragen 0. Beträge stehen nirgends.
alter table sum_requests add column price_class integer not null default 0;
-- Websuchen und abgerufene Seiten: Aufrufe von WebSearch und WebFetch plus die in usage gemeldeten.
alter table sum_requests add column searches integer not null default 0;
alter table sum_requests add column fetches integer not null default 0;
-- Was cache_1h je Anfrage über cache_create hinaus hat; nur bei widersprüchlichen Angaben nicht 0.
alter table sum_requests add column cache_1h_over integer not null default 0;
