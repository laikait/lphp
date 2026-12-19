<?php

declare(strict_types=1);

namespace App\Tests\Feature;

use App\Engine\Activity\ActivitySource;
use App\Engine\Auth\Identity;
use App\Engine\Auth\TenantContext;
use App\Engine\Auth\TenantScope;
use App\Engine\Bootstrap\Bootstrap;
use App\Engine\Cli\Output;
use App\Engine\Config\Config;
use App\Engine\Core\ExecutionContext;
use App\Engine\Database\ConnectionManager;
use App\Engine\Database\SqlSource;
use App\Engine\Http\Client\Client;
use App\Engine\Http\Client\FakeTransport;
use App\Engine\Http\Request;
use App\Engine\Http\Response;
use App\Engine\Http\UploadedFile;
use App\Engine\Mail\Address;
use App\Engine\Mail\Mailer;
use App\Engine\Mail\Transports\ArrayTransport;
use App\Engine\Media\EditorAttachments;
use App\Engine\Media\EditorImages;
use App\Engine\Media\MediaManager;
use App\Engine\Model\Model;
use App\Engine\Notifications\Channels;
use App\Engine\Observability\Toolbar;
use App\Engine\Observability\Tracer;
use App\Engine\Presentation\DataTable;
use App\Engine\Presentation\FormBuilder;
use App\Engine\Presentation\Pdf;
use App\Engine\Realtime\Events;
use App\Engine\Realtime\Gateway;
use App\Engine\Schema\Field;
use App\Engine\Schema\Schema;
use App\Engine\Settings\Settings;
use App\Engine\Storage\Storage;
use App\Engine\Tenancy\TenantResources;
use App\Engine\Workflow\AuditHistory;
use App\Tests\Support\TestCase;

final class EngineServicesTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = \sys_get_temp_dir() . '/lphp-features-' . \bin2hex(\random_bytes(8));
        \mkdir($this->base . '/modules/Shared', 0755, true);
        \file_put_contents($this->base . '/modules/Shared/module.php', '<?php return static function (): void {};');
    }

    protected function tearDown(): void
    {
        self::removeTemporaryDirectory($this->base);
        parent::tearDown();
    }

    /** @param list<string> $args
     * @param array<string,mixed> $config
     * @return array{int,string}
     */
    private function cli(array $args, array $config = []): array
    {
        $config['app']['handle_errors'] = false;
        $app = Bootstrap::create($this->base, ExecutionContext::cli(['laika', ...$args]), $config);
        $stream = \fopen('php://memory', 'r+');
        self::assertIsResource($stream);
        $app->container()->instance(Output::class, new Output($stream, $stream));
        $status = $app->run();
        \rewind($stream);
        $output = (string) \stream_get_contents($stream);
        \fclose($stream);

        return [$status, $output];
    }

    public function test_feature_switches_and_diagnostics(): void
    {
        self::assertSame(0, $this->cli(['engine:check'], ['localization' => ['store' => 'files']])[0]);
        self::assertSame(1, $this->cli(['engine:check'], ['localization' => ['store' => 'files'], 'settings' => ['enabled' => true]])[0]);
        $config = ['modules' => ['paths' => [$this->basePath('modules')]]];
        self::assertStringContainsString('Icons', $this->cli(['engine:list'], $config)[1]);
        self::assertStringContainsString('Workspaces', $this->cli(['engine:list'], $config)[1]);
        self::assertSame(0, $this->cli(['engine:enable', 'Workspaces'], $config)[0]);
        self::assertStringContainsString('enabled', $this->cli(['engine:status', 'Workspaces'], $config)[1]);
        self::assertSame(1, $this->cli(['make:model', 'Example', '--module=Workspaces'], $config)[0]);
        self::assertSame(0, $this->cli(['engine:disable', 'Workspaces'], $config)[0]);
        self::assertSame(0, $this->cli(['engine:enable', 'Notifications'], $config)[0]);
        self::assertStringContainsString('enabled', $this->cli(['engine:status', 'Notifications'], $config)[1]);
        self::assertSame(1, $this->cli(['engine:check'], $config)[0]);
        $config['database'] = ['connections' => ['test' => ['dsn' => 'sqlite:' . $this->base . '/tmp.db']], 'default' => 'test'];
        self::assertStringContainsString('Pending', $this->cli(['engine:check'], $config)[1]);
        self::assertSame(0, $this->cli(['migrate'], $config)[0]);
        self::assertSame(0, $this->cli(['engine:check'], $config)[0]);
        self::assertSame(0, $this->cli(['engine:disable', 'Notifications'], $config)[0]);
        self::assertSame(1, $this->cli(['engine:enable', 'Shared'], $config)[0]);
    }

    public function test_standalone_generators_preserve_existing_modules_and_group_namespaces(): void
    {
        self::assertSame(0, $this->cli(['module:make', 'Plugins/Inventory'])[0]);
        $root = $this->base . '/modules/Plugins/Inventory/';
        $entry = \file_get_contents($root . 'module.php');
        foreach ([
            'http' => ['ShowProduct', 'Http/ShowProduct.php'],
            'command' => ['SyncProducts', 'Commands/SyncProducts.php'],
            'contract' => ['ProductStore', 'Contracts/ProductStore.php'],
            'model' => ['Product', 'Model/Product.php'],
            'template' => ['product-list', 'Templates/product-list.php'],
            'asset' => ['products', 'assets/css/products.css'],
            'lang' => ['bn', 'lang/bn.php'],
            'seeder' => ['products', 'Database/Seeders/products.php'],
        ] as $part => [$name, $path]) {
            [$status, $message] = $this->cli(['make:' . $part, '--name=' . $name, '--module=Inventory']);
            self::assertSame(0, $status, $message);
            self::assertFileExists($root . $path);
            if (\str_ends_with($path, '.php')) {
                \token_get_all((string) \file_get_contents($root . $path), \TOKEN_PARSE);
            }
        }
        self::assertSame($entry, \file_get_contents($root . 'module.php'));
        self::assertStringContainsString('namespace App\Modules\Plugins\Inventory\Model;', (string) \file_get_contents($root . 'Model/Product.php'));
        self::assertInstanceOf(\App\Engine\Migration\Seeder::class, require $root . 'Database/Seeders/products.php');
        self::assertSame(['title' => 'Inventory'], require $root . 'lang/bn.php');
        self::assertSame(0, $this->cli(['make:model', 'Customer'])[0]);
        $file = $this->base . '/modules/Shared/Model/Customer.php';
        self::assertFileExists($file);
        \file_put_contents($file, 'local changes');
        self::assertSame(1, $this->cli(['make:model', 'Customer'])[0]);
        self::assertSame('local changes', \file_get_contents($file));
        self::assertSame(1, $this->cli(['make:template', '../escape'])[0]);
        self::assertSame(1, $this->cli(['make:contract', 'Class'])[0]);
        self::assertSame(1, $this->cli(['make:http', 'Show', '--name=Other'])[0]);
    }

    public function test_new_module_can_register_its_generated_command(): void
    {
        self::assertSame(0, $this->cli(['module:make', 'SalesReport', '--with=commands,contracts,models'])[0]);
        $root = $this->base . '/modules/SalesReport/';
        self::assertFileExists($root . 'Contracts/SalesReportContract.php');
        self::assertFileExists($root . 'Model/SalesReport.php');
        require $root . 'Commands/SalesReportCommand.php';
        [$status, $message] = $this->cli(['sales-report:run']);
        self::assertSame(0, $status, $message);
        self::assertStringContainsString('SalesReportCommand completed.', $message);
    }

    public function test_table_migration_generation(): void
    {
        self::assertSame(0, $this->cli(['make:migration', '--table=product'])[0]);
        $files = \glob($this->base . '/modules/Shared/Database/Migrations/*') ?: [];
        self::assertCount(1, $files);
        self::assertStringEndsWith('_create_product.php', $files[0]);
        $migration = require $files[0];
        self::assertInstanceOf(\App\Engine\Migration\Reversible::class, $migration);
        $db = ConnectionManager::fromArray(['test' => ['dsn' => 'sqlite::memory:']])->connection();
        $migration->up($db->tables());
        self::assertSame(0, $db->table('product')->count());
        $migration->down($db->tables());
        self::assertSame(0, $db->table('sqlite_master')->where('name', 'product')->count());
        self::assertSame(1, $this->cli(['make:migration', '--table=../x'])[0]);
        self::assertSame(1, $this->cli(['make:migration'])[0]);

        \mkdir($this->base . '/modules/Shop');
        \copy($this->base . '/modules/Shared/module.php', $this->base . '/modules/Shop/module.php');
        self::assertSame(0, $this->cli(['make:migration', '--table=order_item', '--module=Shop'])[0]);
        self::assertCount(1, \glob($this->base . '/modules/Shop/Database/Migrations/*_create_order_item.php') ?: []);
    }

    public function test_database_services(): void
    {
        $app = $this->shippedApplication(['database' => ['default' => 'test', 'connections' => ['test' => ['dsn' => 'sqlite::memory:']]], 'workflows' => ['enabled' => true], 'cache' => ['store' => 'array'], 'settings' => ['enabled' => true, 'overrides' => ['app' => ['title' => 'Example']]]])->boot();
        $this->migrate($app);
        $c = $app->container();
        $settings = $c->get(Settings::class);
        $settings->set('Billing.rate', 1.0);
        self::assertSame(1.0, $settings->get('Billing.rate'));
        $settings->set('Billing.rate', false);
        self::assertFalse($settings->get('Billing.rate'));
        $settings->forget('Billing.rate');
        self::assertNull($settings->get('Billing.rate'));
        self::assertSame('Example', $settings->get('app.title'));
        $db = $c->get(ConnectionManager::class)->connection();
        $db->execute('CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT, code TEXT, workspace_id TEXT)');
        $history = new AuditHistory();
        $source = new ActivitySource(new SqlSource($db), $history, 'user1', ['products' => ['name']]);
        $id = $source->insert('products', 'id', ['id' => 1, 'name' => 'milk', 'code' => 'hidden', 'workspace_id' => 'a']);
        self::assertSame(1, $id);
        $source->update('products', 'id', 1, ['name' => 'milk tea']);
        $source->insert('products', 'id', ['id' => 2, 'name' => 'tea', 'workspace_id' => 'b']);
        $page = (new DataTable())->page($db->table('products')->where('workspace_id', 'a'), ['id', 'name'], ['name', 'id'], 'tea', sort: 'name', perPage: 1);
        self::assertSame(1, $page['total']);
        self::assertSame([['id' => 1, 'name' => 'milk tea']], $page['rows']);
        $source->delete('products', 'id', 1);
        $events = $history->forEntity($db, 'products', 1);
        self::assertCount(3, $events);
        self::assertContains('{"name":"milk"}', \array_column($events, 'before_data'));
        self::assertStringNotContainsString('hidden', (string) \json_encode($events));
    }

    public function test_audit_failure_rolls_back_the_change(): void
    {
        $db = ConnectionManager::fromArray(['test' => ['dsn' => 'sqlite::memory:']])->connection();
        $db->execute('CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT)');
        $source = new ActivitySource(new SqlSource($db), new AuditHistory(), 'operator', ['products' => ['name']]);
        try {
            $source->insert('products', 'id', ['name' => 'milk']);
            self::fail('Missing audit storage must abort the operation.');
        } catch (\App\Engine\Database\DatabaseException) {
            self::assertSame(0, $db->table('products')->count());
        }
    }

    public function test_data_table_rejects_a_sort_column_outside_the_allowed_columns(): void
    {
        $db = ConnectionManager::fromArray(['test' => ['dsn' => 'sqlite::memory:']])->connection();
        $this->expectException(\InvalidArgumentException::class);
        (new DataTable())->page($db->table('products'), ['id', 'name'], sort: 'internal');
    }

    public function test_tenant_isolation(): void
    {
        $ctx = new TenantContext();
        $tenants = new TenantResources($ctx, new Config(['tenants' => ['a' => ['connection' => 'one', 'disk' => 'local', 'settings' => ['language' => 'bn']], 'b' => ['disk' => 'local']]]), ConnectionManager::fromArray(['one' => ['dsn' => 'sqlite::memory:']]), Storage::fake());
        $actor = new Identity('user');
        $ctx->run(new TenantScope('a', $actor, 'member'), function () use ($tenants, $ctx, $actor): void {
            self::assertSame('one', $tenants->connection()->name());
            self::assertSame('bn', $tenants->setting('language'));
            $tenants->put('note', 'A');
            $ctx->run(new TenantScope('b', $actor, 'member'), fn() => $tenants->put('note', 'B'));
            self::assertSame('A', $tenants->get('note'));
        });
        self::assertNull($ctx->current());
    }

    public function test_gateway_delivery_and_sse(): void
    {
        $transport = (new FakeTransport())->push()->push()->push();
        $gateway = new Gateway(new Config(['gateways' => \array_fill_keys(['sms', 'webhook', 'websocket'], ['url' => 'https://example.test/send'])]), new Client($transport, resolve: static fn() => ['8.8.8.8']));
        $events = new Events($gateway);
        $mail = new ArrayTransport();
        $channels = new Channels(new Mailer($mail, from: new Address('from@example.org')), $gateway, $events);
        $channels->email('test@example.org', 'title', 'body');
        $channels->sms('test', 'body');
        $channels->webhook('test', 'title', 'body');
        $channels->realtime('private', 'title', 'body');
        self::assertCount(1, $mail->sent());
        self::assertCount(3, $transport->sent());
        self::assertStringContainsString('"channel":"private"', $transport->sent()[2]->body);
        self::assertSame(["id: 1\nevent: change\ndata: 123\n\n"], \iterator_to_array($events->frames([['id' => '1', 'event' => 'change', 'data' => 123]])));
        $this->expectException(\InvalidArgumentException::class);
        \iterator_to_array($events->frames([['event' => "bad\nname", 'data' => 1]]));
    }

    public function test_editor_attachments_use_private_storage_and_check_the_detected_type(): void
    {
        if (!\extension_loaded('fileinfo')) {
            self::markTestSkipped('Attachments require fileinfo.');
        }
        $app = Bootstrap::create($this->base, ExecutionContext::cli(['laika']), ['app' => ['handle_errors' => false]]);
        $handler = new EditorAttachments($app);
        $path = $this->base . '/document';
        \file_put_contents($path, 'A short document.');
        $upload = static fn(string $name) => Request::create('POST', '/files', ['files' => [
            'attachment' => new UploadedFile($path, $name, 'text/plain', 17),
        ]]);
        self::assertSame(422, $handler($upload('notes.pdf'))->status());
        $response = $handler($upload('notes.txt'));
        self::assertSame(201, $response->status());
        $name = \json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR)['name'];
        self::assertFileExists($this->base . '/system/Storage/editor-attachments/' . $name);
        $download = $handler(Request::create('GET', '/files?file=' . $name));
        self::assertSame('A short document.', $download->body());
        self::assertStringStartsWith('attachment;', (string) $download->header('Content-Disposition'));
        self::assertSame(404, $handler(Request::create('GET', '/files?file=unknown'))->status());
    }

    public function test_editor_images_persist_public_files_and_private_search_details(): void
    {
        if (!\extension_loaded('gd')) {
            self::markTestSkipped('The image library requires GD.');
        }
        $app = Bootstrap::create($this->base, ExecutionContext::cli(['laika']), ['app' => ['handle_errors' => false]]);
        $library = new EditorImages($app, new MediaManager(Storage::fake(), new Config([])));
        $list = Request::create('GET', '/demo/media', ['basePath' => '/demo']);
        self::assertSame([], $library(Request::create('GET', '/demo/media'))->data()['images']);
        $file = $this->base . '/upload';
        $upload = static fn(string $name = 'Garden.png') => Request::create('POST', '/demo/media', ['basePath' => '/demo', 'files' => [
            'image' => new UploadedFile($file, $name, 'image/png', (int) \filesize($file)),
        ]]);
        \file_put_contents($file, 'Invalid image');
        self::assertSame(422, $library($upload())->status());
        \file_put_contents($file, \base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));
        self::assertSame(422, $library($upload('Garden.jpg'))->status());
        self::assertSame(422, $library($upload('Garden.txt'))->status());
        self::assertDirectoryDoesNotExist($this->base . '/public/uploads');
        $response = $library($upload());
        self::assertSame(201, $response->status());
        $item = $response->data();
        self::assertSame('Garden', $item['title']);
        self::assertMatchesRegularExpression('/^Garden-[a-f0-9]{16}\.png$/D', $item['name']);
        self::assertSame('/demo/uploads/images/' . $item['name'], $item['src']);
        self::assertFileExists($this->base . '/public/uploads/images/' . $item['name']);
        $details = ['name' => $item['name'], 'title' => 'Tea', 'alt' => 'Tea trees', 'caption' => 'Sylhet'];
        self::assertSame(200, $library(Request::create('POST', '/demo/media', ['body' => $details]))->status());
        self::assertSame($details, \array_intersect_key($library($list)->data()['images'][0], $details));
        $move = static fn(string $folder) => Request::create('POST', '/demo/media', [
            'basePath' => '/demo', 'body' => ['action' => 'move', 'name' => $item['name'], 'folder' => $folder],
        ]);
        self::assertSame(422, $library($move('../invalid'))->status());
        $moved = $library($move('Tea gardens'))->data();
        self::assertSame($item['src'], $moved['src']);
        self::assertSame($details, \array_intersect_key($moved, $details));
        self::assertSame(200, $library(Request::create('POST', '/demo/media', ['body' => $details]))->status());
        self::assertSame('Tea gardens', $library($list)->data()['images'][0]['folder']);
        self::assertSame('', $library($move(''))->data()['folder']);
        self::assertSame(422, $library(Request::create('POST', '/demo/media', ['body' => ['name' => '../image.png']]))->status());
        self::assertFileExists($this->base . '/public' . \substr($item['thumbnail'], 5));
        $usage = new \App\Engine\Media\ImageUsage($app);
        $usage->sync('article:1', '<img src="' . $item['src'] . '"><img src="' . $item['src'] . '">');
        self::assertSame(1, $library($list)->data()['images'][0]['usage']);
        $usage->sync('article:1', '');
        self::assertSame(0, $library($list)->data()['images'][0]['usage']);
        $replace = Request::create('POST', '/demo/media', [
            'basePath' => '/demo', 'body' => ['action' => 'replace', 'name' => $item['name']],
            'files' => ['image' => new UploadedFile($file, 'New.png', 'image/png', (int) \filesize($file))],
        ]);
        $updated = $library($replace)->data();
        self::assertSame($item['src'], $updated['src']);
        self::assertSame('Tea', $updated['title']);
        self::assertSame('New.png', $updated['original']);
        $app->config()->set('media.editor_formats', ['webp']);
        self::assertSame(422, $library($upload())->status());
        $app->config()->set('media.editor_formats', ['png', 'jpeg', 'jpg', 'webp']);
        $disk = new \App\Engine\Storage\MemoryDisk('images', '/cdn/editor');
        $app->container()->instance(Storage::class, new Storage(['images' => static fn() => $disk], 'images'));
        $app->config()->set('media.editor_disk', 'images');
        $stored = $library($upload())->data();
        self::assertSame('/cdn/editor/' . $stored['name'], $stored['src']);
        self::assertTrue($disk->exists($stored['name']));
        self::assertCount(1, $library($list)->data()['images']);
        $app->config()->set('media.editor_disk', '');
        $copy = $library($upload())->data();
        self::assertNotSame($item['name'], $copy['name']);
        self::assertMatchesRegularExpression('/^Tea-Garden-2026-[a-f0-9]{16}\.png$/D', $library($upload('Tea__Garden (2026)!.PNG'))->data()['name']);
        self::assertMatchesRegularExpression('/^image-[a-f0-9]{16}\.png$/D', $library($upload('চা.png'))->data()['name']);
        self::assertCount(4, $library($list)->data()['images']);
        $delete = static fn(string $name) => Request::create('POST', '/demo/media', ['body' => ['action' => 'delete', 'name' => $name]]);
        $metadata = $this->base . '/system/Storage/editor-images/' . \hash('sha256', $item['name']) . '.json';
        self::assertFileExists($metadata);
        self::assertSame(422, $library($delete('../' . $item['name']))->status());
        self::assertSame(['deleted' => $item['name']], $library($delete($item['name']))->data());
        self::assertFileDoesNotExist($this->base . '/public/uploads/images/' . $item['name']);
        self::assertFileDoesNotExist($metadata);
        self::assertFileDoesNotExist($this->base . '/public' . \substr($item['thumbnail'], 5));
        self::assertFileExists($this->base . '/public/uploads/images/' . $copy['name']);
        self::assertCount(3, $library($list)->data()['images']);
        self::assertSame(422, $library($delete($item['name']))->status());
        if (\function_exists('imagewebp')) {
            self::assertSame(422, $library(Request::create('POST', '/demo/media', [
                'body' => ['optimize' => 'webp', 'quality' => '101'],
                'files' => ['image' => new UploadedFile($file, 'Tea.png', 'image/png', (int) \filesize($file))],
            ]))->status());
            $optimized = $library(Request::create('POST', '/demo/media', [
                'body' => ['optimize' => 'webp', 'quality' => '68'],
                'files' => ['image' => new UploadedFile($file, 'Tea.png', 'image/png', (int) \filesize($file))],
            ]));
            self::assertSame(201, $optimized->status());
            $stored = $optimized->data()['name'];
            self::assertStringEndsWith('.webp', $stored);
            $info = \getimagesize($this->base . '/public/uploads/images/' . $stored);
            self::assertIsArray($info);
            self::assertSame(IMAGETYPE_WEBP, $info[2]);
        }
    }

    public function test_media(): void
    {
        $media = new MediaManager(Storage::fake(), new Config(['media' => ['disk' => 'local']]));
        $owner = new class extends Model {
            public function identity(): int
            {
                return 1;
            }
        };
        $file = $this->base . '/image';
        $data = \base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=');
        \file_put_contents($file, $data);
        $id = $media->attach($owner, new UploadedFile($file, '../image.png', null, \strlen($data)), \extension_loaded('gd') ? 32 : null);
        self::assertSame([$id], $media->attachments($owner));
        self::assertSame((string) \strlen($data), $media->download($owner, $id)->header('Content-Length'));
        if (\extension_loaded('gd')) {
            self::assertSame('image/png', $media->download($owner, $id, true)->header('Content-Type'));
        }
        self::assertTrue($media->remove($owner, $id));
        self::assertSame([], $media->attachments($owner));
    }

    public function test_debug_toolbar_requires_both_switches(): void
    {
        foreach ([[true, true], [true, false], [false, true]] as [$debug,$enabled]) {
            $app = $this->shippedApplication(['app' => ['debug' => $debug], 'observability' => ['toolbar' => $enabled]])->boot();
            $page = $app->handle(Request::create('GET', '/'));
            self::assertSame(200, $page->status());
            self::assertSame($debug && $enabled, \str_contains($page->body(), 'laika-toolbar'));
        }
    }

    public function test_presentation(): void
    {
        $app = $this->shippedApplication(['app' => ['debug' => true], 'observability' => ['toolbar' => true]])->boot();
        $c = $app->container();
        $request = Request::create('GET', '/');
        $form = $c->get(FormBuilder::class)->render(Schema::of('Product', Field::string('name')->length(5, 10)), $request, '/save', ['name' => '<x>'], true);
        self::assertStringContainsString('&lt;x&gt;', $form);
        self::assertStringContainsString('name="_token"', $form);
        self::assertStringContainsString('role="alert"', $form);
        $tracer = $c->get(Tracer::class);
        $toolbar = $c->get(Toolbar::class);
        $response = $tracer->within($tracer->beginRequest($request), static fn() => $toolbar(new Response('<body></body>', headers: ['Content-Type' => 'text/html'])));
        self::assertStringContainsString('laika-toolbar', $response->body());
        $pdf = (new Pdf())->report('Invoice', [[1, 'milk']]);
        self::assertStringStartsWith('%PDF', $pdf->body());
    }
}
