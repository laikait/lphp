<?php

declare(strict_types=1);

namespace App\Engine\Workflow;

use App\Engine\Database\Connection;
use App\Engine\Schema\Schema;

interface CsvImport
{
    public function schema(): Schema;

    /** @param array<string, mixed> $row */
    public function import(Connection $db, array $row): void;
}
