<?php

declare(strict_types=1);

namespace Tokenlore\Team;

use Tokenlore\Http\ErrorCode;
use Tokenlore\Http\Response;

// Eine Änderung verstößt gegen „genau ein Admin“ (Übergabe, Sperren). Handler antworten mit 409, bei
// NAME_MISMATCH mit 400 und path username. Geschrieben ist dann nichts.
final class AdminRuleError extends \RuntimeException
{
    /** Den Admin kann niemand sperren. */
    public const ADMIN_PROTECTED = 'admin_protected';
    /** Nur der Admin selbst übergibt seine Rolle. */
    public const NOT_ADMIN = 'not_admin';
    /** Das Ziel der Übergabe ist schon Admin (der Admin selbst). */
    public const TARGET_IS_ADMIN = 'target_is_admin';
    /** Ein gesperrtes Konto kann nicht Admin werden. */
    public const TARGET_DISABLED = 'target_disabled';
    /** Der eingetippte Name passt nicht zum Konto, das Admin werden soll. */
    public const NAME_MISMATCH = 'name_mismatch';

    public function __construct(public readonly string $reason)
    {
        parent::__construct(ErrorCode::message($reason));
    }

    /**
     * Fehlerantwort der API; der Code ist $reason.
     *
     * @param array<string, mixed> $extra weitere Felder, etwa path
     */
    public function response(int $status, array $extra = []): Response
    {
        return ErrorCode::response($status, $this->reason, $extra);
    }
}
