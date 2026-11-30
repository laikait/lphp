<?php

declare(strict_types=1);

namespace App\Engine\Cli\Commands;

use App\Engine\Cli\Output;
use App\Engine\Security\Counters\DatabaseStore;
use App\Engine\Security\RateLimiter;

final class CounterPruneCommand
{
    public function __construct(private readonly RateLimiter $limiter) {}

    public function __invoke(Output $output): int
    {
        $store = $this->limiter->store();
        if (!$store instanceof DatabaseStore) {
            $output->line('No SQL rate-limit counters to prune.');

            return 0;
        }
        $output->line(\sprintf('Pruned %d expired rate-limit counters.', $store->prune()));

        return 0;
    }
}
