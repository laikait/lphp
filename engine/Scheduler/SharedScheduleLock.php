<?php

declare(strict_types=1);

namespace App\Engine\Scheduler;

/** @internal Keeps an occurrence claim after its overlap lease has been released. */
interface SharedScheduleLock extends OwnedScheduleLock
{
    public function claimOccurrence(string $key, int $minute): bool;
}
