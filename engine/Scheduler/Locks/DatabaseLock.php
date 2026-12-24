<?php

declare(strict_types=1);

namespace App\Engine\Scheduler\Locks;

use App\Engine\Database\Connection;
use App\Engine\Scheduler\ScheduleHistory;
use App\Engine\Scheduler\SharedScheduleLock;
use App\Engine\Workflow\UniqueClaim;

/** @internal SQL-backed overlap leases and scheduled-minute claims. */
final class DatabaseLock implements SharedScheduleLock, ScheduleHistory
{
    public const TABLE = 'laika_schedule_locks';

    /** @param \Closure(): Connection $connect */
    public function __construct(private readonly \Closure $connect) {}

    public function describe(): string
    {
        return 'database (shared)';
    }

    public function acquire(string $key, int $seconds, ?string $owner = null): bool
    {
        return $this->claim('lock', $key, $seconds, $owner);
    }

    public function claimOccurrence(string $key, int $minute): bool
    {
        $now = \time();
        if ($minute < \intdiv($now, 60) - 1439) {
            return false;
        }
        $db = ($this->connect)();
        $db->table(self::TABLE)->where('kind', 'occurrence')->where('expires_at', '<=', $now)->delete();

        return $this->claim('occurrence', $key . "\0" . $minute, \max(1, ($minute + 1440) * 60 - $now));
    }

    public function release(string $key, ?string $owner = null): bool
    {
        $query = ($this->connect)()->table(self::TABLE)->where('id', self::id('lock', $key));
        if ($owner !== null) {
            $query = $query->where('owner', $owner);
        }

        return $query->delete() > 0;
    }

    public function heldUntil(string $key): ?int
    {
        $row = ($this->connect)()->table(self::TABLE)->where('id', self::id('lock', $key))
            ->where('expires_at', '>', \time())->first();

        return $row === null ? null : (int) $row['expires_at'];
    }

    public function lastRun(string $key): ?int
    {
        $row = ($this->connect)()->table(self::TABLE)->where('id', self::id('history', $key))->first();

        return $row === null ? null : (int) $row['owner'];
    }

    public function recordRun(string $key, int $time): void
    {
        $db = ($this->connect)();
        $id = self::id('history', $key);

        if ($db->table(self::TABLE)->where('id', $id)->update(['owner' => (string) $time]) > 0) {
            return;
        }

        // The time goes in `owner` so that the table needs no new column.
        UniqueClaim::insert($db, self::TABLE, [
            'id' => $id, 'kind' => 'history', 'task_key' => $key,
            'owner' => (string) $time, 'expires_at' => \PHP_INT_MAX,
        ]);
    }

    public function held(): array
    {
        $keys = [];
        foreach (($this->connect)()->table(self::TABLE)->where('kind', 'lock')->where('expires_at', '>', \time())->get() as $row) {
            $keys[] = (string) $row['task_key'];
        }
        \sort($keys);

        return $keys;
    }

    private function claim(string $kind, string $key, int $seconds, ?string $owner = null): bool
    {
        $db = ($this->connect)();
        $id = self::id($kind, $key);
        $db->table(self::TABLE)->where('id', $id)->where('expires_at', '<=', \time())->delete();

        return UniqueClaim::insert($db, self::TABLE, [
            'id' => $id, 'kind' => $kind, 'task_key' => $kind === 'lock' ? $key : '',
            'owner' => $owner, 'expires_at' => \time() + \max(1, $seconds),
        ]);
    }

    private static function id(string $kind, string $key): string
    {
        return \hash('sha256', $kind . ':' . $key);
    }
}
