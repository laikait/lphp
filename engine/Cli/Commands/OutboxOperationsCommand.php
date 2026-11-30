<?php

declare(strict_types=1);

namespace App\Engine\Cli\Commands;

use App\Engine\Cli\Output;
use App\Engine\Database\ConnectionManager;
use App\Engine\Outbox\Outbox;

final class OutboxOperationsCommand
{
    public function __construct(private readonly Outbox $outbox, private readonly ConnectionManager $connections) {}

    public function status(Output $output, ?string $connection = null): int
    {
        $status = $this->outbox->status($this->connections->connection($connection));
        $output->pairs([
            'Pending' => (string) $status['pending'],
            'Oldest' => $status['oldest_at'] === null ? '-' : \max(0, \time() - $status['oldest_at']) . 's ago',
        ]);

        foreach ($status['recent_errors'] as $row) {
            $output->line(\sprintf('  %s  %s  attempt %d  %s', $row['id'], $row['queue'], $row['attempts'], $row['error']));
        }

        return 0;
    }

    public function retry(Output $output, string $id, ?string $connection = null): int
    {
        if (!$this->outbox->retry($this->connections->connection($connection), $id)) {
            $output->error('No deferred outbox job with that ID is available.');

            return 1;
        }

        $output->success('Relayed outbox job ' . $id . '.');

        return 0;
    }
}
