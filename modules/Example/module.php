<?php

declare(strict_types=1);

use App\Engine\Module\ModuleContext;
use App\Engine\Routing\RouteCollector;
use App\Modules\Example\Forms\FormGallery;
use App\Modules\Example\Tables\TableGallery;

return static function (ModuleContext $module): void {
    $module->name('Example')->version('0.1.0')
        ->description('Removable form and table galleries and local media examples.');

    $module->routes(static function (RouteCollector $routes): void {
        $routes->get('/tables', TableGallery::class)->name('tables');
        $routes->get('/tables/{demo}', TableGallery::class)->name('tables.show');
        $routes->post('/tables/{demo}/{operation}/{id}', [TableGallery::class, 'change'])->name('tables.change');

        $routes->get('/forms', FormGallery::class)->name('forms');
        $routes->get('/forms/options', [FormGallery::class, 'options'])->name('forms.options');
        $routes->get('/forms/images', [FormGallery::class, 'images'])->name('forms.images');
        $routes->post('/forms/images', [FormGallery::class, 'images'])->name('forms.images.write');
        $routes->get('/forms/attachments', [FormGallery::class, 'attachments'])->name('forms.attachments');
        $routes->post('/forms/attachments', [FormGallery::class, 'attachments'])->name('forms.attachments.write');
        $routes->post('/forms', FormGallery::class)->name('forms.post');
        $routes->put('/forms', FormGallery::class)->name('forms.put');
        $routes->patch('/forms', FormGallery::class)->name('forms.patch');
        $routes->delete('/forms', FormGallery::class)->name('forms.delete');
    });
};

