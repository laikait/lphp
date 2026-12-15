<?php

declare(strict_types=1);

namespace App\Engine\Transfers;

use App\Engine\Auth\Authorizer;
use App\Engine\Auth\Identity;
use App\Engine\Auth\TenantScope;
use App\Engine\Config\Config;
use App\Engine\Container\Container;
use App\Engine\Http\HttpException;
use App\Engine\Module\ModuleRegistry;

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
    public function within(Identity $actor, ?string $workspace, \Closure $operation, bool $readWorkspace = false): mixed
    {
        if ($actor->isGuest()) {
            throw HttpException::unauthorized();
        }
        if ($workspace !== null) {
            if (!$this->modules->isEnabled('Workspaces')) {
                throw HttpException::notFound();
            }

            return $this->container->get(WorkspaceAccess::class)->within(
                $actor,
                $workspace,
                'workspace.transfers',
                function (TenantScope $scope) use ($operation, $readWorkspace): mixed {
                    if ($readWorkspace) {
                        $scope->authorize($this->access, 'workspace.read');
                    }

                    return $operation($scope);
                },
            );
        }
        if (!$this->config->bool('Transfers.allow_authenticated')) {
            $this->access->authorize($actor, 'transfers.use');
        }

        return $operation(null);
    }
}
