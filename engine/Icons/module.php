<?php

declare(strict_types=1);

use App\Engine\Container\ServiceRegistrar;
use App\Engine\Icons\Http\IconDemo;
use App\Engine\Icons\IconFactory;
use App\Engine\Icons\IconStyles;
use App\Engine\Module\LegacyFeature;
use App\Engine\Module\ModuleContext;
use App\Engine\Routing\RouteCollector;
use App\Engine\Schema\Field;
use App\Engine\Schema\Schema;
use App\Engine\Template\TemplateHelperCollector;

return static function (ModuleContext $module): void {
    $module->name('Icons')->version('1.0.0')->description('SVG icons, flags, logos, and templates.');

    $module->config(['demo' => false]);
    $module->configSchema(Schema::of('Icons', Field::bool('demo')));
    $module->services(static function (ServiceRegistrar $services): void {
        LegacyFeature::singleton($services, IconFactory::class);
    });

    $module->templates(static function (TemplateHelperCollector $templates): void {
        $templates->function('icon', [IconFactory::class, 'render'], safe: true);
        $templates->function('icon_sprite', [IconFactory::class, 'sprite'], safe: true);
        $templates->function('icon_styles', [IconStyles::class, 'link'], safe: true);
    });

    if (!$module->optionEnabled('demo')) {
        return;
    }

    $module->routes(static function (RouteCollector $routes): void {
        $routes->get('/icons-demo', IconDemo::class)->name('icons.demo')->meta(['openapi' => false]);
    });

    $module->onBoot(static function (IconFactory $icons): void {
        $icons->alias('lphp-demo:save', 'device-floppy');
    });
};
