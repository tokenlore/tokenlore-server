<?php

declare(strict_types=1);

namespace Tokenlore\Team;

use Tokenlore\Http\ErrorCode;
use Tokenlore\Http\Response;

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

    /** Grund => Code der API-Antwort (Http\ErrorCode). */
    private const CODES = [
        self::GONE => 'link_gone',
        self::WRONG_CODE => 'wrong_code',
        self::UNKNOWN => 'link_not_found',
        self::NOT_OPEN => 'link_not_open',
        self::FOR_ADMIN => 'link_for_admin',
        self::FOR_DISABLED => 'link_for_disabled',
        self::NOTE_INVALID => 'note_invalid',
    ];

    /**
     * @param int $attemptsLeft bei WRONG_CODE: verbleibende Versuche (0: der Link ist verbraucht)
     * @param int|null $linkId bei WRONG_CODE: ID des Links (für das Sicherheitsprotokoll)
     */
    public function __construct(public readonly string $reason, public readonly int $attemptsLeft = 0, public readonly ?int $linkId = null)
    {
        parent::__construct(ErrorCode::message(self::CODES[$reason], $this->params()));
    }

    /**
     * Fehlerantwort der API zu diesem Fehler.
     *
     * @param array<string, mixed> $extra weitere Felder, etwa path oder attempts_left
     */
    public function response(int $status, array $extra = []): Response
    {
        return ErrorCode::response($status, self::CODES[$this->reason], $extra + $this->params());
    }

    /** @return array<string, int> Platzhalter der Meldung */
    private function params(): array
    {
        return $this->reason === self::NOTE_INVALID ? ['max' => Links::NOTE_MAX] : [];
    }
}
