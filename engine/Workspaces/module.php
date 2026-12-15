<?php

declare(strict_types=1);

use App\Engine\Auth\AccessCollector;
use App\Engine\Config\Config;
use App\Engine\Container\Container;
use App\Engine\Container\ServiceRegistrar;
use App\Engine\Module\LegacyFeature;
use App\Engine\Module\ModuleContext;
use App\Engine\Module\ModuleRegistry;
use App\Engine\Routing\RouteCollector;
use App\Engine\Schema\Field;
use App\Engine\Schema\Schema;
use App\Engine\Transfers\WorkspaceAccess;
use App\Engine\Workspaces\WorkspaceEndpoints;
use App\Engine\Workspaces\WorkspaceRecordsExport;
use App\Engine\Workspaces\WorkspaceRecordsImport;
use App\Engine\Workspaces\Workspaces;

return static function (ModuleContext $module): void {
    $module->name('Workspaces')
            ->version('1.0.0')
            ->description('Workspace memberships and tenant-scoped application resources.');
    $module->optionally('Accounts');
    $module->config(['routes' => true]);
    $module->configSchema(Schema::of('Workspaces', Field::bool('routes')));
    $module->services(static function (ServiceRegistrar $services): void {
        LegacyFeature::singleton($services, Workspaces::class);
        $services->factory(WorkspaceAccess::class, static fn(Container $container): Workspaces => $container->get(Workspaces::class));
    });
    $module->onBoot(static function (Config $config, ModuleRegistry $modules): void {
        if (!$modules->isEnabled('Transfers')) {
            return;
        }
        $config->defaults('Transfers', [
            'imports' => ['workspace-records' => ['scope' => 'workspace', 'handler' => WorkspaceRecordsImport::class]],
            'exports' => ['workspace-records' => ['scope' => 'workspace', 'handler' => WorkspaceRecordsExport::class]],
        ]);
    });
    $module->access(static function (AccessCollector $access): void {
        $access->capability('workspace.read', 'Read workspace data.');
        $access->capability('workspace.write', 'Write workspace data.');
        $access->capability('workspace.members', 'Manage workspace membership.');
        $access->capability('workspace.transfers', 'Run data transfers for this workspace.');
        $access->role(Workspaces::VIEWER, ['workspace.read']);
        $access->role(Workspaces::EDITOR, ['workspace.write', 'workspace.transfers'], [Workspaces::VIEWER]);
        $access->role(Workspaces::OWNER, ['workspace.members'], [Workspaces::EDITOR]);
    });
    if (!$module->optionEnabled('routes', true)) {
        return;
    }
    $module->routes(static function (RouteCollector $routes): void {
        $routes->group('/workspaces', static function (RouteCollector $routes): void {
            $routes->get('', [WorkspaceEndpoints::class, 'listing'])->name('index');
            $routes->post('', [WorkspaceEndpoints::class, 'create'])->name('create')->meta(['rate_limit' => '10/1m']);
            $routes->get('/current', [WorkspaceEndpoints::class, 'current'])->name('current');
            $routes->post('/accept', [WorkspaceEndpoints::class, 'accept'])->name('accept')->meta(['rate_limit' => '10/1m']);
            $routes->get('/{workspace}', [WorkspaceEndpoints::class, 'show'])->name('show');
            $routes->post('/{workspace}/switch', [WorkspaceEndpoints::class, 'switch'])->name('switch');
            $routes->get('/{workspace}/members', [WorkspaceEndpoints::class, 'members'])->name('members.index');
            $routes->post('/{workspace}/invitations', [WorkspaceEndpoints::class, 'invite'])->name('invitations.create')->meta(['rate_limit' => '10/1m']);
            $routes->patch('/{workspace}/members/{user}', [WorkspaceEndpoints::class, 'changeRole'])->name('members.update');
            $routes->delete('/{workspace}/members/{user}', [WorkspaceEndpoints::class, 'remove'])->name('members.remove');
            $routes->get('/{workspace}/records/{record}', [WorkspaceEndpoints::class, 'record'])->name('records.show');
            $routes->put('/{workspace}/records/{record}', [WorkspaceEndpoints::class, 'save'])->name('records.save');
            $routes->get('/{workspace}/records/{record}/audit', [WorkspaceEndpoints::class, 'audit'])->name('records.audit');
        }, name: 'workspaces.', meta: ['auth' => true, 'openapi' => false]);
    });
};
