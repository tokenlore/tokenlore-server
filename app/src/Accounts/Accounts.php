<?php

declare(strict_types=1);

namespace Tokenlore\Accounts;

use Tokenlore\Db\Database;
use Tokenlore\Util\Names;
use Tokenlore\Util\Sql;

// Accounts: display names (like Rename in internal/accounts; check with Util\Names like names.Clean).
final class Accounts
{
    public function __construct(private readonly Database $db)
    {
    }

    /** Sets the display name of an account; an empty name (only whitespace) removes it. */
    public function rename(int $uid, string $accountId, string $name): void
    {
        $name = Names::trimSpace($name) === '' ? '' : (Names::clean($name) ?? throw AccountError::invalid());
        $st = Sql::run($this->db->pdo(), "update accounts set display_name = nullif(?, '') where user_id = ? and account_id = ?",
            [$name, $uid, $accountId]);
        if ($st->rowCount() === 0) {
            throw AccountError::notFound();
        }
    }
}
