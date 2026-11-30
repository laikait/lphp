<?php

declare(strict_types=1);

namespace App\Engine\Scheduler;

/** A schedule store that can atomically release only the matching acquisition. */
interface OwnedScheduleLock extends ScheduleLock
{
    public function acquire(string $key, int $seconds, ?string $owner = null): bool;

    public function release(string $key, ?string $owner = null): bool;
}
