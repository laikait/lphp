<?php

declare(strict_types=1);

namespace App\Modules\Transfers;

use App\Engine\Auth\Authorizer;
use App\Engine\Auth\Identity;
use App\Engine\Auth\TenantScope;
use App\Engine\Config\Config;
use App\Engine\Container\Container;
use App\Engine\Http\HttpException;
use App\Engine\Module\ModuleRegistry;
use App\Modules\Workspaces\Workspaces;

final class TransferAccess
{
    public function __construct(
        private readonly Authorizer $access,
        private readonly Config $config,
        private readonly Container $container,
        private readonly ModuleRegistry $modules,
    ) {}

    /**
     * @template T
     * @param \Closure(?TenantScope): T $operation
     * @return T
     */
    public function within(Identity $actor, ?string $workspace, \Closure $operation): mixed
    {
        if ($actor->isGuest()) {
            throw HttpException::unauthorized();
        }
        if ($workspace !== null) {
            if (!$this->modules->isEnabled('Workspaces')) {
                throw HttpException::notFound();
            }

            return $this->container->get(Workspaces::class)->within($actor, $workspace, 'workspace.transfers', $operation);
        }
        if (!$this->config->bool('Transfers.allow_authenticated')) {
            $this->access->authorize($actor, 'transfers.use');
        }

        return $operation(null);
    }
}
