<?php

declare(strict_types=1);

use App\Engine\Auth\AccessCollector;
use App\Engine\Cli\CommandCollector;
use App\Engine\Container\ServiceRegistrar;
use App\Engine\Module\ModuleContext;
use App\Engine\Routing\RouteCollector;
use App\Modules\Transfers\PruneTransfers;
use App\Modules\Transfers\TransferEndpoints;
use App\Modules\Transfers\Transfers;
use App\Modules\Transfers\WorkspaceRecordsExport;
use App\Modules\Transfers\WorkspaceRecordsImport;

return static function (ModuleContext $module): void {
    $module->name('Transfers')->version('1.0.0')->description('Authorized CSV import, export, and transfer history.');
    $module->optionally('Accounts')->optionally('Workspaces');
    $module->config([
        'allow_authenticated' => false,
        'disk' => 'local',
        'queue' => null,
        'download_ttl' => 86400,
        'pending_ttl' => 604800,
        'imports' => ['workspace-records' => ['scope' => 'workspace', 'handler' => WorkspaceRecordsImport::class]],
        'exports' => ['workspace-records' => ['scope' => 'workspace', 'handler' => WorkspaceRecordsExport::class]],
    ]);
    $module->services(static function (ServiceRegistrar $services): void {
        $services->singleton(Transfers::class);
    });
    $module->access(static function (AccessCollector $access): void {
        $access->capability('transfers.use', 'Create and download your own account-scoped CSV transfers.');
        $access->role('transfers.user', ['transfers.use']);
    });
    $module->commands(static function (CommandCollector $commands): void {
        $commands->add('transfers:prune', PruneTransfers::class)
            ->describe('Remove expired transfer files and rejection data while retaining history.')
            ->option('limit', 'Maximum number to clean.', default: '100');
    });
    $module->routes(static function (RouteCollector $routes): void {
        $routes->group('/transfers', static function (RouteCollector $routes): void {
            $routes->get('', [TransferEndpoints::class, 'listing'])->name('index');
            $routes->get('/catalog', [TransferEndpoints::class, 'catalog'])->name('catalog');
            $routes->post('/imports/{type}', [TransferEndpoints::class, 'startImport'])->name('imports.create')->meta(['rate_limit' => '10/1m']);
            $routes->post('/exports/{type}', [TransferEndpoints::class, 'startExport'])->name('exports.create')->meta(['rate_limit' => '10/1m']);
            $routes->get('/{id}', [TransferEndpoints::class, 'status'])->name('status');
            $routes->get('/{id}/download', [TransferEndpoints::class, 'download'])->name('download');
            $routes->get('/{id}/rejections', [TransferEndpoints::class, 'report'])->name('rejections');
        }, name: 'transfers.', meta: ['auth' => true, 'openapi' => false]);
    });
};
