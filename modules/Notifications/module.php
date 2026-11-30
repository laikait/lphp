<?php

declare(strict_types=1);

use App\Engine\Container\ServiceRegistrar;
use App\Engine\Hook\HookEngine;
use App\Engine\Module\ModuleContext;
use App\Engine\Routing\RouteCollector;
use App\Engine\Schema\Field;
use App\Engine\Schema\Schema;
use App\Modules\Notifications\NotificationEndpoints;
use App\Modules\Notifications\Notifications;

return static function (ModuleContext $module): void {
    $module->name('Notifications')
        ->version('1.0.0')
        ->description('Private in-app notifications and unread counts.');
    $module->config(['page_size' => 20]);
    $module->configSchema(Schema::of('Notifications', Field::int('page_size')->range(1, 100)));
    $module->services(static function (ServiceRegistrar $services): void {
        $services->singleton(Notifications::class);
    });
    $module->routes(static function (RouteCollector $routes): void {
        $routes->group('/notifications', static function (RouteCollector $routes): void {
            $routes->get('', [NotificationEndpoints::class, 'listing'])->name('index');
            $routes->get('/unread-count', [NotificationEndpoints::class, 'count'])->name('count');
            $routes->get('/{id}', [NotificationEndpoints::class, 'show'])->where('id', '[0-9a-f]{64}')->name('show');
            $routes->post('/{id}/read', [NotificationEndpoints::class, 'read'])->where('id', '[0-9a-f]{64}')->name('read');
            $routes->post('/read-all', [NotificationEndpoints::class, 'readAll'])->name('read-all');
        }, name: 'notifications.', meta: ['auth' => true, 'openapi' => false]);
    });
    $module->onBoot(static function (HookEngine $hooks, Notifications $notifications): void {
        $hooks->add('transfers.export.ready', static function (string $recipient, string $id) use ($notifications): void {
            $notifications->send(
                $recipient,
                'Your export is ready',
                'Download your CSV before the export expires.',
                route: 'transfers.download',
                parameters: ['id' => $id],
                dedupeKey: 'transfers.export.ready:' . $id,
            );
        }, module: 'Notifications');
    });
};
