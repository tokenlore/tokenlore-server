<?php

declare(strict_types=1);

namespace Tokenlore\Team;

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

    private const MESSAGES = [
        self::ADMIN_PROTECTED => 'Der Admin kann nicht gesperrt werden',
        self::NOT_ADMIN => 'Nur der Admin kann seine Rolle übergeben',
        self::TARGET_IS_ADMIN => 'Das Konto ist schon Admin',
        self::TARGET_DISABLED => 'Ein gesperrtes Konto kann nicht Admin werden',
        self::NAME_MISMATCH => 'Der Name passt nicht zum Konto',
    ];

    public function __construct(public readonly string $reason)
    {
        parent::__construct(self::MESSAGES[$reason]);
    }
}
