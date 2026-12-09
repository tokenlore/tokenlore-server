-- Schalter „Team-Übersicht“ je Konto: 1 heißt, das Mitglied sieht die Team-Seite mit den Zahlen aller Konten (nur
-- lesend, über /api/team/*). Jedes bestehende und jedes neue Konto startet mit 0 (aus); nur der Admin schaltet um
-- (Team\TeamView). Beim Admin selbst zählt der Wert nicht, er sieht die Team-Seite immer; gesperrte Konten behalten
-- ihren Wert, bis sie entsperrt sind.
alter table users add column team_view integer not null default 0 check (team_view in (0, 1));
