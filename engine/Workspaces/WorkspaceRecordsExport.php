<?php

declare(strict_types=1);

namespace App\Engine\Workspaces;

use App\Engine\Auth\Identity;
use App\Engine\Auth\TenantScope;
use App\Engine\Database\Connection;
use App\Engine\Transfers\CsvExport;

final class WorkspaceRecordsExport implements CsvExport
{
    public function rows(Connection $db, Identity $actor, ?TenantScope $workspace): iterable
    {
        if ($workspace === null) {
            throw new \LogicException('The workspace record export requires a workspace.');
        }
        yield ['id', 'value'];
        foreach ($workspace->table($db, Workspaces::RECORDS)->select('id', 'value')->orderBy('id')->cursor() as $row) {
            yield [(string) $row['id'], (string) $row['value']];
        }
    }
}
