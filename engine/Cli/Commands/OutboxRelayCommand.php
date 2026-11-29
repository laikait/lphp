<?php

declare(strict_types=1);

namespace App\Engine\Cli\Commands;

use App\Engine\Cli\Output;
use App\Engine\Database\ConnectionManager;
use App\Engine\Outbox\Outbox;

final class OutboxRelayCommand
{
    public function __construct(
        private readonly Outbox $outbox,
        private readonly ConnectionManager $connections,
    ) {}

    public function __invoke(Output $output, ?string $connection = null, int $limit = 100): int
    {
        $count = $this->outbox->relay($this->connections->connection($connection), $limit);
        $output->success(\sprintf('Relayed %d outbox job(s).', $count));

        return 0;
    }
}
