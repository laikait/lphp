<?php

declare(strict_types=1);

namespace App\Engine\Transfers;

use App\Engine\Auth\Identity;
use App\Engine\Auth\TenantScope;

interface WorkspaceAccess
{
    /**
     * @template T
     * @param \Closure(TenantScope): T $operation
     * @return T
     */
    public function within(Identity $actor, string $id, string $capability, \Closure $operation): mixed;
}
