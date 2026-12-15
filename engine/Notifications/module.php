<?php

declare(strict_types=1);

use App\Engine\Container\ServiceRegistrar;
use App\Engine\Hook\HookEngine;
use App\Engine\Module\LegacyFeature;
use App\Engine\Module\ModuleContext;
use App\Engine\Module\ModuleRegistry;
use App\Engine\Notifications\NotificationEndpoints;
use App\Engine\Notifications\Notifications;
use App\Engine\Routing\RouteCollector;
use App\Engine\Routing\Router;
use App\Engine\Schema\Field;
use App\Engine\Schema\Schema;

return static function (ModuleContext $module): void {
    $module->name('Notifications')
        ->version('1.0.0')
        ->description('Private in-app notifications and unread counts.');
    $module->config(['routes' => true, 'page_size' => 20]);
    $module->configSchema(Schema::of('Notifications', Field::bool('routes'), Field::int('page_size')->range(1, 100)));
    $module->services(static function (ServiceRegistrar $services): void {
        LegacyFeature::singleton($services, Notifications::class);
    });
    $module->onBoot(static function (HookEngine $hooks, Notifications $notifications, Router $router, ModuleRegistry $modules): void {
        if (!$modules->isEnabled('Transfers')) {
            return;
        }
        $hooks->add('transfers.export.ready', static function (string $recipient, string $id) use ($notifications, $router): void {
            $notifications->send(
                $recipient,
                'Your export is ready',
                'Download your CSV before the export expires.',
                route: $router->route('transfers.download') === null ? null : 'transfers.download',
                parameters: ['id' => $id],
                dedupeKey: 'transfers.export.ready:' . $id,
            );
        }, module: 'Notifications');
    });
    if (!$module->optionEnabled('routes', true)) {
        return;
    }

    $module->routes(static function (RouteCollector $routes): void {
        $routes->group('/notifications', static function (RouteCollector $routes): void {
            $routes->get('', [NotificationEndpoints::class, 'listing'])->name('index');
            $routes->get('/unread-count', [NotificationEndpoints::class, 'count'])->name('count');
            $routes->get('/{id}', [NotificationEndpoints::class, 'show'])->where('id', '[0-9a-f]{64}')->name('show');
            $routes->post('/{id}/read', [NotificationEndpoints::class, 'read'])->where('id', '[0-9a-f]{64}')->name('read');
            $routes->post('/read-all', [NotificationEndpoints::class, 'readAll'])->name('read-all');
        }, name: 'notifications.', meta: ['auth' => true, 'openapi' => false]);
    });
};
