<?php

declare(strict_types=1);

namespace Tokenlore\Http;

// Schnittstelle zur Sitzungsprüfung; die Umsetzung liefert die Sitzungsverwaltung (Task 5).
interface SessionResolver
{
    /**
     * Prüft ein Sitzungs-Token (Form ist schon geprüft) zum Zeitpunkt $now (Unix-Sekunden).
     * null: unbekannt, abgelaufen oder Konto gesperrt. team_view: Schalter „Team-Übersicht“; fehlt er, gilt aus.
     *
     * @return array{uid:int,csrf:string,role:string,team_view?:bool}|null
     */
    public function user(string $token, int $now): ?array;
}
