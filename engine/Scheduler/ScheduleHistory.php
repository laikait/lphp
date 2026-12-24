<?php

declare(strict_types=1);

namespace App\Engine\Scheduler;

/**
 * When each ->catchUp() schedule last ran, kept by the store that keeps locks.
 *
 * Only those schedules need it: everything else is a pure function of the
 * clock. It lives with the locks so that hosts sharing one share the other.
 * A store that loses a record costs one missed catch-up, never an extra run.
 */
interface ScheduleHistory
{
    /** The unix time recorded for this schedule, or null when there is none. */
    public function lastRun(string $key): ?int;

    /** Replace the record. It does not expire. */
    public function recordRun(string $key, int $time): void;
}
