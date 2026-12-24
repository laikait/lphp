<?php

declare(strict_types=1);

namespace App\Engine\Scheduler\Locks;

use App\Engine\Scheduler\OwnedScheduleLock;
use App\Engine\Scheduler\ScheduleHistory;

/**
 * A lock that lives for one process.
 *
 * For tests, and for a command that fans work out and drains it in the same
 * run. It is **not** the default and must never be: the scheduler's process is
 * started fresh by cron every minute and exits, so a lock held in its memory is
 * gone before the run it was meant to exclude ever starts. A memory lock in
 * production is a lock that has never once stopped anything.
 *
 * What it is genuinely good for is reading. Expiry and the taking-over of an
 * abandoned lock are three lines here and a filesystem race there, so this is
 * the implementation to read first and the conformance suite is what keeps the
 * other one honest against it.
 */
final class MemoryLock implements OwnedScheduleLock, ScheduleHistory
{
    /** @var array<string, array{expiresAt: int, owner: ?string}> */
    private array $locks = [];

    /** @var array<string, int> */
    private array $runs = [];

    public function lastRun(string $key): ?int
    {
        return $this->runs[$key] ?? null;
    }

    public function recordRun(string $key, int $time): void
    {
        $this->runs[$key] = $time;
    }

    public function describe(): string
    {
        return 'memory (this process only)';
    }

    public function acquire(string $key, int $seconds, ?string $owner = null): bool
    {
        if ($this->heldUntil($key) !== null) {
            return false;
        }

        $this->locks[$key] = ['expiresAt' => \time() + \max(1, $seconds), 'owner' => $owner];

        return true;
    }

    public function release(string $key, ?string $owner = null): bool
    {
        if (!isset($this->locks[$key]) || ($owner !== null && $this->locks[$key]['owner'] !== $owner)) {
            return false;
        }

        unset($this->locks[$key]);

        return true;
    }

    public function heldUntil(string $key): ?int
    {
        $expires = $this->locks[$key]['expiresAt'] ?? null;

        return $expires !== null && $expires > \time() ? $expires : null;
    }

    public function held(): array
    {
        $keys = [];

        foreach ($this->locks as $key => $record) {
            if ($record['expiresAt'] > \time()) {
                $keys[] = $key;
            }
        }

        \sort($keys);

        return $keys;
    }

    public function flush(): int
    {
        $count = \count($this->locks);
        $this->locks = [];

        return $count;
    }
}
