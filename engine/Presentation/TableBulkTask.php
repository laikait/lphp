<?php

declare(strict_types=1);

namespace App\Engine\Presentation;

interface TableBulkTask extends TableTask
{
    /** Apply an idempotent change to an authorized batch.
     * @param list<array<string,mixed>> $rows
     * @param array<string,scalar|null> $context
     */
    public function apply(string $action, array $rows, array $context): void;
}
