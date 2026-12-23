<?php

declare(strict_types=1);

namespace Tokenlore\Team;

use Tokenlore\Http\ErrorCode;
use Tokenlore\Http\Response;

// Eine Einladung lässt sich nicht anlegen, prüfen, einlösen, erneut senden, zurückziehen oder entfernen.
// Handler: GONE 404 (öffentlich immer dieselbe Meldung, auch für unbekannte Links), EMAIL_TAKEN 409, UNKNOWN 404,
// NOT_OPEN 409, STILL_OPEN 409, INVITE_OPEN 409 mit id (der offenen Einladung).
final class LinkError extends \RuntimeException
{
    /** Link unbekannt, abgelaufen, eingelöst, zurückgezogen oder durch „Erneut senden“ ersetzt. */
    public const GONE = 'gone';
    /** Die eingeladene Adresse hängt inzwischen an einem Konto; die Einladung gilt danach nicht mehr. */
    public const EMAIL_TAKEN = 'email_taken';
    /** Verwaltung: keine Einladung mit dieser ID. */
    public const UNKNOWN = 'unknown';
    /** Zurückziehen: die Einladung gilt schon nicht mehr. */
    public const NOT_OPEN = 'not_open';
    /** Entfernen: die Einladung gilt (noch oder nach „Erneut senden“ wieder). */
    public const STILL_OPEN = 'still_open';
    /** Einladen: für die Adresse gibt es schon eine offene Einladung (dort „Erneut senden“). */
    public const INVITE_OPEN = 'invite_open';

    /** Grund => Code der API-Antwort (Http\ErrorCode). */
    private const CODES = [
        self::GONE => 'link_gone',
        self::EMAIL_TAKEN => 'invite_email_taken',
        self::UNKNOWN => 'link_not_found',
        self::NOT_OPEN => 'link_not_open',
        self::STILL_OPEN => 'link_still_open',
        self::INVITE_OPEN => 'invite_open',
    ];

    /** @param int|null $linkId bei INVITE_OPEN: ID der offenen Einladung */
    public function __construct(public readonly string $reason, public readonly ?int $linkId = null)
    {
        parent::__construct(ErrorCode::message(self::CODES[$reason]));
    }

    /**
     * Fehlerantwort der API zu diesem Fehler; bei INVITE_OPEN mit id.
     *
     * @param array<string, mixed> $extra weitere Felder, etwa path
     */
    public function response(int $status, array $extra = []): Response
    {
        return ErrorCode::response($status, self::CODES[$this->reason], $extra + ($this->linkId === null ? [] : ['id' => $this->linkId]));
    }
}
