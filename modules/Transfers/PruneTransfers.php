<?php

declare(strict_types=1);

namespace App\Modules\Transfers;

use App\Engine\Cli\Output;
use App\Engine\Config\Config;

final class PruneTransfers
{
    public function __construct(private readonly Transfers $transfers, private readonly Config $config) {}

    public function __invoke(Output $output, int $limit = 100): int
    {
        if (!$this->config->bool('workflows.enabled')) {
            $output->error('Enable WORKFLOWS_ENABLED and migrate the default database before pruning transfers.');

            return 1;
        }
        $output->line(\sprintf('Cleaned %d expired transfers.', $this->transfers->prune($limit)));

        return 0;
    }
}
