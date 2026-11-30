<?php

declare(strict_types=1);

namespace App\Engine\Workflow;

use App\Engine\Database\Connection;

final class OptimisticLock
{
    /** @param array<string, mixed> $changes */
    public function update(
        Connection $db,
        string $table,
        int|string $id,
        int $expected,
        array $changes,
        string $versionColumn = 'version',
        string $key = 'id',
    ): int {
        if ($expected < 0 || $expected === \PHP_INT_MAX || $versionColumn === $key
            || \array_key_exists($key, $changes) || \array_key_exists($versionColumn, $changes)) {
            throw new \InvalidArgumentException('Provide a valid expected version and leave the key and version out of the changes.');
        }

        return $db->transaction(static function (Connection $db) use ($table, $key, $id, $expected, $changes, $versionColumn): int {
            $next = $expected + 1;
            $updated = $db->table($table)->where($key, $id)->where($versionColumn, $expected)
                ->update([...$changes, $versionColumn => $next]);

            if ($updated !== 1) {
                throw new StaleWrite();
            }

            return $next;
        });
    }
}
