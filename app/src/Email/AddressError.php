<?php

declare(strict_types=1);

namespace Tokenlore\Email;

use Tokenlore\Http\ErrorCode;
use Tokenlore\Http\Response;

// Eine Adresse lässt sich nicht setzen oder bestätigen (Addresses). Handler: INVALID und UNCHANGED 400 mit path email,
// TAKEN und FOR_ADMIN 409, WRONG_CODE 400 (ohne Zahl der verbleibenden Versuche).
final class AddressError extends \RuntimeException
{
    /** Keine gültige Adresse (Mail\Message::validAddress: nur ASCII, höchstens 254 Zeichen). */
    public const INVALID = 'invalid';
    /**
     * Die Adresse hängt schon an einem anderen Konto: beim Setzen durch den Admin und beim Bestätigen, wenn sie unterwegs
     * vergeben wurde. Beim Anfordern eines Codes nie (Addresses::requestCode antwortet dann wie sonst, I5).
     */
    public const TAKEN = 'taken';
    /** Die Adresse ist schon die bestätigte eigene. */
    public const UNCHANGED = 'unchanged';
    /** Code falsch, abgelaufen, verbraucht oder keiner unterwegs: für alle dieselbe Antwort. */
    public const WRONG_CODE = 'wrong_code';
    /** Der Admin setzt Adressen nur für Mitglieder; seine eigene ändert er unter Einstellungen → Sicherheit. */
    public const FOR_ADMIN = 'for_admin';

    /** Grund => Code der API-Antwort (Http\ErrorCode). */
    private const CODES = [
        self::INVALID => 'email_invalid',
        self::TAKEN => 'email_taken',
        self::UNCHANGED => 'email_unchanged',
        self::WRONG_CODE => 'email_code_wrong',
        self::FOR_ADMIN => 'email_for_admin',
    ];

    public function __construct(public readonly string $reason)
    {
        parent::__construct(ErrorCode::message(self::CODES[$reason]));
    }

    /** @param array<string, mixed> $extra weitere Felder, etwa path */
    public function response(int $status, array $extra = []): Response
    {
        return ErrorCode::response($status, self::CODES[$this->reason], $extra);
    }
}
