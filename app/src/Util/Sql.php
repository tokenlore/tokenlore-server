<?php

declare(strict_types=1);

namespace Tokenlore\Util;

use PDO;
use PDOStatement;

// Short form for queries with parameters.
final class Sql
{
    /**
     * Runs a query with parameters; integers are bound as a number (not as text),
     * so comparisons and arithmetic in SQLite work without conversion.
     *
     * @param list<int|string|null> $args
     */
    public static function run(PDO $pdo, string $sql, array $args = []): PDOStatement
    {
        $st = $pdo->prepare($sql);
        foreach (array_values($args) as $i => $v) {
            $st->bindValue($i + 1, $v, match (true) {
                is_int($v) => PDO::PARAM_INT,
                $v === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            });
        }
        $st->execute();
        return $st;
    }
}
