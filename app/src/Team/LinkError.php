<?php

declare(strict_types=1);

namespace Tokenlore\Team;

// Ein Link zum Einladen oder Zurücksetzen lässt sich nicht anlegen, prüfen, einlösen, neu erzeugen oder zurückziehen.
// Handler: GONE 404 (öffentlich immer dieselbe Meldung, auch für unbekannte Links), WRONG_CODE 403 mit attempts_left,
// UNKNOWN 404, NOT_OPEN/FOR_ADMIN/FOR_DISABLED 409, NOTE_INVALID 400 mit path note.
final class LinkError extends \RuntimeException
{
    /** Link unbekannt, abgelaufen, eingelöst, zurückgezogen, ersetzt oder durch falsche Codes verbraucht. */
    public const GONE = 'gone';
    /** Falscher Code; zählt als Fehlversuch. */
    public const WRONG_CODE = 'wrong_code';
    /** Verwaltung: keinen Link mit dieser ID. */
    public const UNKNOWN = 'unknown';
    /** Zurückziehen: der Link gilt schon nicht mehr. */
    public const NOT_OPEN = 'not_open';
    /** Für den Admin gibt es keinen Link zum Zurücksetzen (er nutzt sein Passwort oder den Notfall-Zugang). */
    public const FOR_ADMIN = 'for_admin';
    /** Für gesperrte Konten gibt es keinen Link zum Zurücksetzen. */
    public const FOR_DISABLED = 'for_disabled';
    /** Notiz zu lang oder mit Steuerzeichen. */
    public const NOTE_INVALID = 'note_invalid';

    private const MESSAGES = [
        self::GONE => 'Dieser Link gilt nicht mehr. Bitte den Admin um einen neuen.',
        self::WRONG_CODE => 'Der Code stimmt nicht',
        self::UNKNOWN => 'Link nicht gefunden',
        self::NOT_OPEN => 'Der Link gilt schon nicht mehr',
        self::FOR_ADMIN => 'Für den Admin gibt es keinen Link zum Zurücksetzen',
        self::FOR_DISABLED => 'Für ein gesperrtes Konto gibt es keinen Link zum Zurücksetzen',
        self::NOTE_INVALID => 'Die Notiz darf höchstens ' . Links::NOTE_MAX . ' Zeichen lang sein und keine Zeilenumbrüche enthalten',
    ];

    /**
     * @param int $attemptsLeft bei WRONG_CODE: verbleibende Versuche (0: der Link ist verbraucht)
     * @param int|null $linkId bei WRONG_CODE: ID des Links (für das Sicherheitsprotokoll)
     */
    public function __construct(public readonly string $reason, public readonly int $attemptsLeft = 0, public readonly ?int $linkId = null)
    {
        parent::__construct(self::MESSAGES[$reason]);
    }
}
