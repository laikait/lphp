<?php

declare(strict_types=1);

namespace App\Engine\Workflow;

use App\Engine\Database\ConnectionManager;
use App\Engine\Queue\Job;

final class RunCsvImport implements Job
{
    public function __construct(private readonly string $connection, private readonly string $id) {}

    public function handle(ConnectionManager $connections, CsvImports $imports): void
    {
        $imports->process($connections->connection($this->connection), $this->id);
    }
}
