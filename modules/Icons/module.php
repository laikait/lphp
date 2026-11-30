<?php

declare(strict_types=1);

use App\Engine\Container\Container;
use App\Engine\Container\ServiceRegistrar;
use App\Engine\Module\ModuleContext;
use App\Engine\Routing\RouteCollector;
use App\Engine\Template\TemplateHelperCollector;
use App\Modules\Icons\Http\IconDemo;
use App\Modules\Icons\IconFactory;
use App\Modules\Icons\IconStyles;

return static function (ModuleContext $module): void {
    $module->name('Icons')->version('1.0.0')->description('SVG icons, flags, logos, and templates.');

    $module->services(static function (ServiceRegistrar $services): void {
        $services->singleton(IconFactory::class);

        // Shared service for modules written against the former factory name.
        $legacy = 'App\Engine\Icons\IconFactory';
        if (!class_exists($legacy, false)) {
            class_alias(IconFactory::class, $legacy);
        }
        $services->singleton($legacy, static fn(Container $container): IconFactory => $container->get(IconFactory::class));
    });

    $module->templates(static function (TemplateHelperCollector $templates): void {
        $templates->function('icon', [IconFactory::class, 'render'], safe: true);
        $templates->function('icon_sprite', [IconFactory::class, 'sprite'], safe: true);
        $templates->function('icon_styles', [IconStyles::class, 'link'], safe: true);
    });

    $module->routes(static function (RouteCollector $routes): void {
        $routes->get('/icons-demo', IconDemo::class)->name('icons.demo')->meta(['openapi' => false]);
    });

    $module->onBoot(static function (IconFactory $icons): void {
        $icons->alias('lphp-demo:save', 'device-floppy');
    });
};
