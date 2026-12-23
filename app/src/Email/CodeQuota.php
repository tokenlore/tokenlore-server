<?php

declare(strict_types=1);

namespace Tokenlore\Email;

use PDO;
use Tokenlore\RateLimit\Limits;
use Tokenlore\Util\Sql;

// Limits for code mails (table code_mails, values in RateLimit\Limits): per account and purpose a spacing and a
// daily number, for the whole server a number per hour across all purposes. A slot is reserved in the same transaction
// in which the code is created (reserve), so before sending: two simultaneous requests thus do not get past the
// limit together. If sending fails, release returns the slot; failed sendings do not count.
final class CodeQuota
{
    private const DAY = 86400;
    private const HOUR = 3600;

    /** Purpose => [spacing in seconds, number per day]. */
    private const PER_ACCOUNT = [
        Codes::CONFIRM => [Limits::CONFIRM_CODE_INTERVAL, Limits::CONFIRM_CODES_PER_DAY],
        Codes::RESET => [Limits::RESET_CODE_INTERVAL, Limits::RESET_CODES_PER_DAY],
    ];

    private function __construct()
    {
    }

    /**
     * Reserves a slot for a code mail to $uid and returns its ID for release. Cleans up entries older than a day.
     * Errors: CodeLimit with the wait time until the next free slot (the longest of the reached limits).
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
            // A slot becomes free when the oldest of the last $perDay entries is a day old.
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

    /** Returns the slot $id (sending failed). */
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
