<?php

declare(strict_types=1);

namespace App\Engine\Workflow;

use App\Engine\Database\Connection;
use App\Engine\Database\DatabaseException;

/** A unique insert isolated by a savepoint so duplicates leave the transaction usable. */
final class UniqueClaim
{
    /** @param array<string, mixed> $values */
    public static function insert(Connection $db, string $table, array $values): bool
    {
        try {
            $db->transaction(static fn() => $db->table($table)->insert($values));
        } catch (DatabaseException $failure) {
            for ($cause = $failure->getPrevious(); $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof \PDOException && self::duplicate($cause, $db->driver())) {
                    return false;
                }
            }

            throw $failure;
        }

        return true;
    }

    private static function duplicate(\PDOException $error, string $driver): bool
    {
        $info = $error->errorInfo ?? [];
        $code = (int) ($info[1] ?? 0);

        return match ($driver) {
            'pgsql' => ($info[0] ?? null) === '23505',
            'mysql' => $code === 1062,
            'sqlsrv' => \in_array($code, [2601, 2627], true),
            'sqlite' => \in_array($code, [1555, 2067], true)
                || ($code === 19 && \str_contains($error->getMessage(), 'UNIQUE constraint failed')),
            default => false,
        };
    }
}
