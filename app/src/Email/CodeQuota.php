<?php

declare(strict_types=1);

namespace Tokenlore\Email;

use PDO;
use Tokenlore\RateLimit\Limits;
use Tokenlore\Util\Sql;

// Grenzen für Code-Mails (Tabelle code_mails, Werte in RateLimit\Limits): je Konto und Zweck ein Abstand und eine
// Tageszahl, für den ganzen Server eine Zahl je Stunde über alle Zwecke. Ein Platz wird in derselben Transaktion belegt,
// in der der Code entsteht (reserve), also vor dem Versand: Zwei gleichzeitige Anfragen kommen so nicht gemeinsam an der
// Grenze vorbei. Scheitert der Versand, gibt release den Platz zurück; gescheiterte Versände zählen nicht.
final class CodeQuota
{
    private const DAY = 86400;
    private const HOUR = 3600;

    /** Zweck => [Abstand in Sekunden, Anzahl je Tag]. */
    private const PER_ACCOUNT = [
        Codes::CONFIRM => [Limits::CONFIRM_CODE_INTERVAL, Limits::CONFIRM_CODES_PER_DAY],
        Codes::RESET => [Limits::RESET_CODE_INTERVAL, Limits::RESET_CODES_PER_DAY],
    ];

    private function __construct()
    {
    }

    /**
     * Belegt einen Platz für eine Code-Mail an $uid und liefert seine ID für release. Räumt Einträge älter als einen Tag
     * ab. Fehler: CodeLimit mit der Wartezeit bis zum nächsten freien Platz (die längste der erreichten Grenzen).
     */
    public static function reserve(PDO $pdo, int $uid, string $purpose, int $now): int
    {
        [$interval, $perDay] = self::PER_ACCOUNT[$purpose] ?? throw new \InvalidArgumentException('Unknown code purpose: ' . $purpose);
        $del = $pdo->prepare('delete from code_mails where sent_at <= ?');
        $del->bindValue(1, $now - self::DAY, PDO::PARAM_INT);
        $del->execute();

        $wait = 0;
        $mine = self::times($pdo, 'select sent_at from code_mails where user_id = ? and purpose = ? and sent_at > ? order by sent_at',
            [$uid, $purpose, $now - self::DAY]);
        if ($mine !== []) {
            $wait = max($wait, end($mine) + $interval - $now);
        }
        if (count($mine) >= $perDay) {
            // Frei wird ein Platz, wenn der älteste der letzten $perDay Einträge einen Tag alt ist.
            $wait = max($wait, $mine[count($mine) - $perDay] + self::DAY - $now);
        }
        $all = self::times($pdo, 'select sent_at from code_mails where sent_at > ? order by sent_at', [$now - self::HOUR]);
        if (count($all) >= Limits::CODE_MAILS_PER_HOUR) {
            $wait = max($wait, $all[count($all) - Limits::CODE_MAILS_PER_HOUR] + self::HOUR - $now);
        }
        if ($wait > 0) {
            throw new CodeLimit($wait);
        }
        $st = $pdo->prepare('insert into code_mails (user_id, purpose, sent_at) values (?, ?, ?)');
        $st->bindValue(1, $uid, PDO::PARAM_INT);
        $st->bindValue(2, $purpose);
        $st->bindValue(3, $now, PDO::PARAM_INT);
        $st->execute();
        return (int) $pdo->lastInsertId();
    }

    /** Gibt den Platz $id zurück (Versand gescheitert). */
    public static function release(PDO $pdo, int $id): void
    {
        $st = $pdo->prepare('delete from code_mails where id = ?');
        $st->bindValue(1, $id, PDO::PARAM_INT);
        $st->execute();
    }

    /**
     * @param list<int|string> $args
     * @return list<int>
     */
    private static function times(PDO $pdo, string $sql, array $args): array
    {
        return array_map('intval', Sql::run($pdo, $sql, $args)->fetchAll(PDO::FETCH_COLUMN));
    }
}
