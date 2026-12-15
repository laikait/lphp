<?php

declare(strict_types=1);

use App\Engine\Auth\AccessCollector;
use App\Engine\Collaboration\Collaboration;
use App\Engine\Collaboration\EditorEndpoint;
use App\Engine\Container\ServiceRegistrar;
use App\Engine\Module\ModuleContext;
use App\Engine\Routing\RouteCollector;
use App\Engine\Schema\Field;
use App\Engine\Schema\Schema;

return static function (ModuleContext $module): void {
    $module->name('Collaboration')->version('1.0.0')
        ->description('Shared editor revisions, inline discussions and change reviews.');
    $module->config(['routes' => true, 'retain' => 0]);
    $module->configSchema(Schema::of('Collaboration', Field::bool('routes'), Field::int('retain')->range(0, 10000)));
    $module->services(static function (ServiceRegistrar $services): void {
        $services->singleton(Collaboration::class);
    });
    $module->access(static function (AccessCollector $access): void {
        $access->capability('collaboration.view', 'Read shared revisions, comments and changes.');
        $access->capability('collaboration.comment', 'Comment and reply to threads.');
        $access->capability('collaboration.suggest', 'Submit tracked changes for review.');
        $access->capability('collaboration.review', 'Accept or reject proposed changes.');
        $access->capability('collaboration.save', 'Save or restore shared revisions.');
        $access->role('collaboration.reader', ['collaboration.view']);
        $access->role('collaboration.contributor', ['collaboration.comment', 'collaboration.suggest'], ['collaboration.reader']);
        $access->role('collaboration.editor', ['collaboration.review', 'collaboration.save'], ['collaboration.contributor']);
    });
    if ($module->optionEnabled('routes', true)) {
        $module->routes(static function (RouteCollector $routes): void {
            $routes->group('/editor/collaboration', static function (RouteCollector $routes): void {
                $routes->get('', EditorEndpoint::class)->name('read');
                $routes->post('', EditorEndpoint::class)->name('write');
            }, name: 'collaboration.', meta: ['auth' => true, 'openapi' => false]);
        });
    }
};
