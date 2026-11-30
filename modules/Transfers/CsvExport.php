<?php

declare(strict_types=1);

namespace App\Modules\Transfers;

use App\Engine\Auth\Identity;
use App\Engine\Auth\TenantScope;
use App\Engine\Database\Connection;

interface CsvExport
{
    /**
     * Yield a header followed by the authorized rows. Use a query cursor for large exports.
     *
     * @return iterable<list<string|int|float|null>>
     */
    public function rows(Connection $db, Identity $actor, ?TenantScope $workspace): iterable;
}
