<?php

declare(strict_types=1);

namespace App\Modules\Transfers;

use App\Engine\Auth\TenantContext;
use App\Engine\Database\Connection;
use App\Engine\Schema\Field;
use App\Engine\Schema\Schema;
use App\Engine\Workflow\CsvImport;
use App\Modules\Workspaces\Workspaces;

final class WorkspaceRecordsImport implements CsvImport
{
    public function __construct(private readonly TenantContext $context, private readonly Workspaces $workspaces) {}

    public function schema(): Schema
    {
        return Schema::of(
            'WorkspaceRecordsCsv',
            Field::string('id')->required()->pattern('/\A[a-z0-9][a-z0-9_-]{0,63}\z/'),
            Field::string('value')->required()->length(1, 4096),
        );
    }

    /** @param array<string, mixed> $row */
    public function import(Connection $db, array $row): void
    {
        $this->workspaces->saveRecord($db, $this->context->require(), (string) $row['id'], (string) $row['value'], 'workspace.record.import');
    }
}
