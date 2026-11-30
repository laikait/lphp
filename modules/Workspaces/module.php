<?php

declare(strict_types=1);

use App\Engine\Auth\AccessCollector;
use App\Engine\Container\ServiceRegistrar;
use App\Engine\Module\ModuleContext;
use App\Engine\Routing\RouteCollector;
use App\Modules\Workspaces\WorkspaceEndpoints;
use App\Modules\Workspaces\Workspaces;

return static function (ModuleContext $module): void {
    $module->name('Workspaces')->version('1.0.0')->description('Workspace memberships and tenant-scoped application resources.');
    $module->optionally('Accounts');
    $module->services(static function (ServiceRegistrar $services): void {
        $services->singleton(Workspaces::class);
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
    $module->routes(static function (RouteCollector $routes): void {
        $routes->group('/workspaces', static function (RouteCollector $routes): void {
            $routes->get('', [WorkspaceEndpoints::class, 'listing']);
            $routes->post('', [WorkspaceEndpoints::class, 'create'])->meta(['rate_limit' => '10/1m']);
            $routes->get('/current', [WorkspaceEndpoints::class, 'current']);
            $routes->post('/accept', [WorkspaceEndpoints::class, 'accept'])->meta(['rate_limit' => '10/1m']);
            $routes->get('/{workspace}', [WorkspaceEndpoints::class, 'show']);
            $routes->post('/{workspace}/switch', [WorkspaceEndpoints::class, 'switch']);
            $routes->get('/{workspace}/members', [WorkspaceEndpoints::class, 'members']);
            $routes->post('/{workspace}/invitations', [WorkspaceEndpoints::class, 'invite'])->meta(['rate_limit' => '10/1m']);
            $routes->patch('/{workspace}/members/{user}', [WorkspaceEndpoints::class, 'changeRole']);
            $routes->delete('/{workspace}/members/{user}', [WorkspaceEndpoints::class, 'remove']);
            $routes->get('/{workspace}/records/{record}', [WorkspaceEndpoints::class, 'record']);
            $routes->put('/{workspace}/records/{record}', [WorkspaceEndpoints::class, 'save']);
            $routes->get('/{workspace}/records/{record}/audit', [WorkspaceEndpoints::class, 'audit']);
        }, meta: ['auth' => true, 'openapi' => false]);
    });
};
