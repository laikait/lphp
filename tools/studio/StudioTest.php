<?php

declare(strict_types=1);

use App\Engine\Database\ConnectionManager;
use App\Engine\Http\Request;
use App\Engine\Security\Signer;
use App\Tests\Support\TestCase;

require_once __DIR__ . '/Studio.php';

final class StudioTest extends TestCase
{
    private string $root;
    private Studio $studio;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/studio-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/modules', 0700, true);
        $this->studio = new Studio($this->root);
    }

    protected function tearDown(): void
    {
        self::removeTemporaryDirectory($this->root);
        parent::tearDown();
    }

    private function renameProject(): void
    {
        mkdir("$this->root/vendor");
        mkdir("$this->root/config");
        mkdir("$this->root/engine");
        copy(dirname(__DIR__, 2) . '/engine/bootstrap.php', "$this->root/engine/bootstrap.php");
        file_put_contents("$this->root/vendor/autoload.php", '<?php return require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';');
        file_put_contents("$this->root/config/database.php", "<?php return ['default'=>'main','connections'=>['main'=>['dsn'=>'sqlite:$this->root/test.db']]];");
        $this->generate(['module' => 'Invoice','parts' => ['database']]);
        $this->generate(['module' => 'Order','requires' => 'Invoice']);
    }

    public function test_rename_preserves_uuid_updates_references_and_refuses_stale_previews(): void
    {
        $this->renameProject();
        $folder = "$this->root/modules";
        $uuid = $this->studio->handle(['action' => 'list'])['identities']['Invoice']['uuid'];
        file_put_contents("$this->root/config/Invoice.php", "<?php return ['limit'=>3];");
        file_put_contents("$folder/Order/Link.php", <<<'CODE'
<?php
use App\Modules\Invoice\Http\Index;
$view->render('@Invoice/index');
$asset->module('Invoice', 'logo.png');
CODE);
        $request = ['action' => 'rename','module' => 'Invoice','destination' => 'Shop/Billing/Receipt','newId' => 'Sales'];
        $preview = $this->studio->handle($request);
        file_put_contents("$folder/Order/Link.php", "\n// changed", FILE_APPEND);
        try {
            $this->studio->handle($request + ['apply' => $preview['apply'],'confirm' => 'Sales']);
            self::fail('The old preview must be rejected.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Preview changed', $error->getMessage());
        }
        $preview = $this->studio->handle($request);
        $result = $this->studio->handle($request + ['apply' => $preview['apply'],'confirm' => 'Sales']);
        self::assertFileExists("$this->root/" . $result['backup'] . '/restore.json');
        self::assertFileExists("$this->root/config/Sales.php");
        self::assertFileDoesNotExist("$this->root/config/Invoice.php");
        self::assertDirectoryDoesNotExist("$folder/Invoice");
        $backups = $this->studio->handle(['action' => 'backups','module' => 'Shop/Billing/Receipt']);
        self::assertSame('Invoice', $backups['moves'][0]['from']);
        self::assertSame($uuid, $result['uuid']);
        self::assertStringContainsString("->requires('Sales'", file_get_contents("$folder/Order/module.php"));
        $text = file_get_contents("$folder/Order/Link.php");
        self::assertStringContainsString('App\Modules\Shop\Billing\Receipt\Http\Index', $text);
        self::assertStringContainsString('@Sales/index', $text);
        self::assertStringContainsString("module('Sales'", $text);
        $request['module'] = $request['destination'];
        $request['newId'] = 'Receipts';
        $preview = $this->studio->handle($request);
        $this->studio->handle($request + ['apply' => $preview['apply'],'confirm' => 'Receipts']);
        $meta = $this->studio->handle(['action' => 'list'])['identities'][$request['module']];
        self::assertSame($uuid, $meta['uuid']);
        self::assertSame(['Invoice','Sales'], $meta['aliases']);
        $this->expectExceptionMessage('Module ID already in use');
        $this->generate(['module' => 'Invoice']);
    }

    public function test_failed_boot_restores_the_original_module_and_other_sources(): void
    {
        $this->renameProject();
        $folder = "$this->root/modules";
        $entry = '<?php if (basename(__DIR__) === "Broken") throw new RuntimeException("Refuse boot"); return static function ($m) {};';
        file_put_contents("$folder/Invoice/module.php", $entry);
        $other = file_get_contents("$folder/Order/module.php");
        $request = ['action' => 'rename','module' => 'Invoice','destination' => 'Group/Broken','newId' => 'Broken'];
        $preview = $this->studio->handle($request);
        try {
            $this->studio->handle($request + ['apply' => $preview['apply'],'confirm' => 'Broken']);
            self::fail('Verification must refuse the new module.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Rename rolled back', $error->getMessage());
        }
        self::assertDirectoryDoesNotExist("$folder/Group");
        self::assertSame($entry, file_get_contents("$folder/Invoice/module.php"));
        self::assertSame($other, file_get_contents("$folder/Order/module.php"));
        self::assertFileDoesNotExist("$this->root/config/modules.php");
    }

    public function test_failed_history_update_rolls_back_both_rows_files_and_activation(): void
    {
        $this->renameProject();
        $db = new App\Engine\Database\Connection(App\Engine\Database\ConnectionConfig::of('main', "sqlite:$this->root/test.db"));
        $history = new App\Engine\Migration\MigrationRepository($db, 'migrations');
        $history->create();
        foreach ([1,2] as $i) {
            $history->record(new App\Engine\Migration\MigrationFile('Invoice', "2026_01_01_00000{$i}_items", ''), 1, $i);
        }
        $db->execute("CREATE TRIGGER stop_update BEFORE UPDATE ON migrations WHEN old.position=2 BEGIN SELECT RAISE(ABORT, 'stop'); END");
        $before = $history->ran();
        $switch = "$this->root/system/Runtime/module-activation.json";
        mkdir(dirname($switch), 0700, true);
        file_put_contents($switch, '{"Invoice":true}');
        $request = ['action' => 'rename','module' => 'Invoice','destination' => 'Invoice','newId' => 'Sales'];
        $preview = $this->studio->handle($request);
        self::assertCount(2, $preview['state']['rows']);
        try {
            $this->studio->handle($request + ['apply' => $preview['apply'],'confirm' => 'Sales']);
            self::fail('The second update must fail.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Rename rolled back', $error->getMessage());
        }
        self::assertSame($before, $history->ran());
        self::assertSame('{"Invoice":true}', file_get_contents($switch));
        self::assertSame('Invoice', $this->studio->handle(['action' => 'list'])['ids']['Invoice']);
        $db->execute('DROP TRIGGER stop_update');
        $preview = $this->studio->handle($request);
        $this->studio->handle($request + ['apply' => $preview['apply'],'confirm' => 'Sales']);
        self::assertSame(['Sales','Sales'], array_column($history->ran(), 'module'));
        self::assertSame(['Sales' => true], json_decode(file_get_contents($switch), true));
    }

    public function test_old_history_is_resolved_and_rollback_forgets_the_physical_key(): void
    {
        $db = new App\Engine\Database\Connection(App\Engine\Database\ConnectionConfig::of('main', 'sqlite::memory:'));
        $registry = new App\Engine\Module\ModuleRegistry();
        $identity = App\Engine\Module\ModuleIdentity::from(['uuid' => App\Engine\Module\ModuleIdentity::uuid(),'id' => 'Sales','aliases' => ['Invoice']]);
        $registry->add(App\Engine\Module\ModuleDefinition::create('/modules/Sales', 'Sales', identity: $identity));
        $history = new App\Engine\Migration\MigrationRepository($db, 'migrations', $registry);
        $history->create();
        $history->record(new App\Engine\Migration\MigrationFile('Invoice', '2026_01_01_000000_items', ''), 1, 1);
        $id = 'Sales:2026_01_01_000000_items';
        self::assertSame([$id], array_keys($history->ran()));
        $history->forget($id);
        self::assertSame([], $history->ran());
    }

    public function test_literal_edits_preserve_handwritten_code(): void
    {
        $this->generate([]);
        $file = $this->root . '/modules/StudioExample/module.php';
        $body = <<<'CODE'
<?php
return static function ($context) {
    // Preserve this.
    $context->name('Original')->version("1.0.0")->description(getenv('LABEL'));
};
CODE;
        file_put_contents($file, $body);
        $details = $this->studio->handle(['action' => 'properties','module' => 'StudioExample']);
        self::assertSame(['name' => 'Original','version' => '1.0.0'], $details['properties']);
        $this->generate(['kind' => 'properties','values' => ['name' => 'New'],'digest' => $details['digest']]);
        self::assertSame(str_replace('Original', 'New', $body), file_get_contents($file));
        self::assertStringContainsString('$context->routes(', Source::append($body, '    $module->routes($callback);'));
        $this->expectExceptionMessage('Module changed');
        $this->generate(['kind' => 'properties','values' => ['name' => 'Late'],'digest' => $details['digest']]);
    }

    public function test_schema_edits_and_explicit_forward_only_drop(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Needs SQLite');
        }
        $this->generate([]);
        $db = new App\Engine\Database\Connection(App\Engine\Database\ConnectionConfig::of('main', 'sqlite::memory:'));
        $db->execute('CREATE TABLE items (id INTEGER PRIMARY KEY, title TEXT, code TEXT)');
        $db->execute("INSERT INTO items VALUES (1, 'Example', 'A')");
        $make = function (string $operation, array $options = []) {
            [$path] = $this->generate(['kind' => 'migration','table' => 'items','alter' => true,'column' => 'title','operation' => $operation] + $options);
            return require $this->root . '/modules/StudioExample/' . $path;
        };
        $rename = $make('rename', ['target' => 'label']);
        $rename->up($db->tables());
        self::assertSame('Example', $db->select('SELECT label FROM items')[0]['label']);
        $rename->down($db->tables());
        foreach (['index','unique'] as $op) {
            $index = $make($op, ['additional' => 'code']);
            $index->up($db->tables());
            self::assertCount(1, $db->select("PRAGMA index_list('items')"));
            $index->down($db->tables());
            self::assertCount(0, $db->select("PRAGMA index_list('items')"));
        }
        $drop = $make('drop', ['confirmDrop' => 'items.title']);
        self::assertFalse(method_exists($drop, 'down'));
        $drop->up($db->tables());
        self::assertSame(['id','code'], array_keys($db->select('SELECT * FROM items')[0]));
        $this->expectExceptionMessage('Confirm the permanent data loss');
        $make('drop');
    }

    public function test_visual_design_renders_data_and_protects_custom_source(): void
    {
        $this->generate([]);
        $design = ['blocks' => [
            ['type' => 'Title','text' => 'Hi {{customer.name}}'],
            ['type' => 'Text','text' => '<example>'],
            ['type' => 'Table','text' => 'title, price'],
            ['type' => 'Link','text' => 'More','url' => '/shop'],
        ]];
        $options = ['kind' => 'design','name' => 'catalog','design' => $design];
        $this->generate($options);
        $folder = "$this->root/modules/StudioExample/Templates";
        $customer = ['name' => 'A & B'];
        $rows = [['title' => 'Paper','price' => 20]];
        $e = static fn($value) => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        ob_start();
        require "$folder/catalog.php";
        $html = ob_get_clean();
        self::assertStringContainsString('Hi A &amp; B', $html);
        self::assertStringContainsString('&lt;example&gt;', $html);
        self::assertStringContainsString('Paper', $html);
        self::assertStringContainsString('Hi A &amp; B', ViewDesigner::render($design, compact('customer', 'rows')));
        $options['revision'] = hash_file('sha256', "$folder/catalog.studio.json");
        file_put_contents("$folder/catalog.php", "\n<!-- custom -->", FILE_APPEND);
        $this->expectExceptionMessage('changed outside the designer');
        $this->generate($options);
    }

    public function test_group_round_trip_preserves_module_uuids_and_dependencies(): void
    {
        $this->generate(['module' => 'Billing/Invoice','version' => '1.2.0']);
        $this->generate(['module' => 'Billing/Nested/Order','requires' => 'Invoice ^1.1','qualified' => true]);
        $package = $this->studio->handle(['action' => 'exportGroup','group' => 'Billing']);
        mkdir("$this->root/target/modules", 0750, true);
        $target = new Studio("$this->root/target");
        $request = ['action' => 'installGroup','archive' => $package['archive'],'group' => 'Billing'];
        $preview = $target->handle($request);
        self::assertSame([], $target->handle(['action' => 'list'])['modules']);
        $target->handle($request + ['apply' => $preview['apply']]);
        self::assertSame($this->studio->handle(['action' => 'list'])['identities'], $target->handle(['action' => 'list'])['identities']);
        self::assertSame(['Invoice' => '^1.1'], $target->handle(['action' => 'index'])['catalog']['Billing/Nested/Order']['dependencies']);
        $this->expectExceptionMessage('Group already exists');
        $target->handle($request);
    }

    public function test_dependency_edits_preserve_fluent_calls_and_refuse_cycles(): void
    {
        $this->generate(['module' => 'Bill']);
        $this->generate(['module' => 'Order']);
        $options = ['kind' => 'dependency','module' => 'Bill','target' => 'Order','constraint' => '*'];
        $this->generate($options);
        try {
            $this->generate(['module' => 'Order','target' => 'Bill'] + $options);
            self::fail('Must block dependency cycles');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('cycle', $e->getMessage());
        }
        $this->generate(['constraint' => '^0.1'] + $options);
        self::assertSame(['Order' => '^0.1'], $this->studio->handle(['action' => 'index'])['catalog']['Bill']['dependencies']);
        $this->generate(['remove' => true] + $options);
        self::assertSame([], $this->studio->handle(['action' => 'index'])['catalog']['Bill']['dependencies']);
        $source = '<?php return function ($m){$m->name("A")->requires("Order")->version("1.0.0");};';
        self::assertSame(str_replace('->requires("Order")', '', $source), Source::dependency($source, 'Order', '*', true));
    }

    private function generate(array $options): array
    {
        $request = $options + ['action' => 'generate', 'module' => 'StudioExample', 'kind' => 'module', 'parts' => []];
        $preview = $this->studio->handle($request);
        $result = $this->studio->handle($request + $preview);
        self::assertSame(array_keys($preview['files']), $result['created']);
        foreach ($preview['files'] as $path => $text) {
            self::assertSame($text, file_get_contents($this->root . '/modules/' . $request['module'] . '/' . $path));
        }
        return $result['created'];
    }

    public function test_editor_preserves_previous_versions_and_rejects_stale_edits(): void
    {
        $this->generate(['parts' => ['database', 'http', 'seeder']]);
        $this->generate(['kind' => 'http', 'name' => 'Show']);
        $file = ['module' => 'StudioExample', 'file' => 'Http/Show.php'];
        $read = $this->studio->handle(['action' => 'read'] + $file);
        $save = ['action' => 'save', 'content' => $read['content'] . "// test\n", 'hash' => $read['hash']] + $file;
        $result = $this->studio->handle($save);
        self::assertSame($read['content'], file_get_contents($this->root . '/' . $result['backup']));
        $this->expectExceptionMessage('changed on disk');
        $this->studio->handle($save);
    }

    public function test_broken_php_is_rejected_before_saving(): void
    {
        $this->generate([]);
        $file = ['module' => 'StudioExample', 'file' => 'module.php'];
        $read = $this->studio->handle(['action' => 'read'] + $file);
        $this->expectException(RuntimeException::class);
        try {
            $this->studio->handle(['action' => 'save', 'content' => '<?php invalid !', 'hash' => $read['hash']] + $file);
        } finally {
            self::assertSame($read, $this->studio->handle(['action' => 'read'] + $file));
        }
    }

    public function test_duplicate_components_are_rejected(): void
    {
        $this->generate(['parts' => ['http']]);
        $this->expectExceptionMessage('Cannot overwrite');
        $this->generate(['kind' => 'http', 'name' => 'Index']);
    }

    public function test_handwritten_duplicate_can_be_qualified_without_rewriting_either_entry(): void
    {
        $entry = '<?php return static function ($app) {};';
        foreach (['Billing/Invoice', 'Accounting/Invoice'] as $path) {
            mkdir("$this->root/modules/$path", 0700, true);
            file_put_contents("$this->root/modules/$path/module.php", $entry);
        }
        $catalog = $this->studio->handle(['action' => 'index'])['catalog'];
        self::assertStringContainsString('Duplicate ID Invoice', $catalog['Accounting/Invoice']['problems'][0]);
        $this->generate(['module' => 'Accounting/Invoice','kind' => 'qualify','target' => 'Accounting_Invoice']);
        $found = (new App\Engine\Module\ModuleDiscovery($this->root, ['modules/**']))->scan();
        self::assertSame(['Accounting_Invoice','Invoice'], array_column($found, 'id'));
        foreach ($found as $module) {
            self::assertSame($entry, file_get_contents($module->entryFile));
        }
    }

    public function test_nested_modules_have_stable_ids_in_components_blueprints_and_dependencies(): void
    {
        $this->generate(['module' => 'Billing/Invoice','parts' => ['http']]);
        $module = 'Region/Accounting/Invoice';
        $id = 'Region_Accounting_Invoice';
        $fields = [['name' => 'title','type' => 'string','size' => 50]];
        $this->generate(compact('module', 'fields') + ['crud' => true,'table' => 'regional_invoices','parts' => ['database','templates','model'],'requires' => 'Invoice']);
        $this->generate(compact('module') + ['kind' => 'test']);
        $fields[0]['label'] = 'Invoice title';
        $this->generate(compact('module', 'fields') + ['kind' => 'regenerate']);
        $list = $this->studio->handle(['action' => 'list']);
        self::assertSame(['Billing/Invoice' => 'Invoice',$module => $id], $list['ids']);
        $dir = "$this->root/modules/$module";
        self::assertFileExists("$dir/Model/$id.php");
        self::assertFileExists("$dir/Tests/{$id}Test.php");
        self::assertStringContainsString("@$id/", file_get_contents("$dir/Http/Records.php"));
        $this->generate(['module' => 'Billing/Automation','requires' => "Invoice\n$id"]);
        $catalog = $this->studio->handle(['action' => 'index'])['catalog'];
        self::assertSame([], $catalog['Billing/Automation']['problems']);
        self::assertSame(['Invoice' => '*',$id => '*'], $catalog['Billing/Automation']['dependencies']);
        $this->expectExceptionMessage('outside existing modules');
        $this->generate(['module' => "$module/Invalid"]);
    }

    public function test_grouped_modules_are_discovered_without_running_their_code(): void
    {
        $this->generate(['module' => 'Shop/Inventory', 'parts' => ['http']]);
        $dir = $this->root . '/modules/Shop/Inventory';
        file_put_contents($dir . '/module.php', '<?php throw new Exception();');
        self::assertSame(['Shop/Inventory'], $this->studio->handle(['action' => 'list'])['modules']);
        self::assertStringContainsString('namespace App\\Modules\\Shop\\Inventory\\Http;', file_get_contents($dir . '/Http/Index.php'));
        $this->expectExceptionMessage('Module ID already in use');
        $this->generate(['module' => 'INVENTORY']);
    }

    public function test_preview_is_bound_to_the_generated_source(): void
    {
        $request = ['action' => 'generate', 'module' => 'Product', 'kind' => 'module', 'parts' => ['model']];
        $preview = $this->studio->handle($request);
        $request['parts'][] = 'http';
        $this->expectExceptionMessage('Preview changed');
        try {
            $this->studio->handle($request + $preview);
        } finally {
            self::assertDirectoryDoesNotExist($this->root . '/modules/Product');
        }
    }

    public function test_linked_component_folders_are_ignored(): void
    {
        $this->generate([]);
        if (!function_exists('symlink') || !@symlink($this->root, $this->root . '/modules/StudioExample/Http')) {
            self::markTestSkipped('Links unavailable');
        }
        self::assertSame(['module.identity.json','module.php'], $this->studio->handle(['action' => 'files', 'module' => 'StudioExample'])['files']);
        $this->expectExceptionMessage('follow links');
        $this->generate(['kind' => 'http', 'name' => 'Show']);
    }

    public function test_crud_boots_and_updates_only_the_selected_row(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Needs SQLite');
        }
        $paths = $this->generate([
            'crud' => true, 'table' => 'studio_products', 'parts' => ['database', 'http', 'templates', 'command', 'seeder'],
            'fields' => [
                ['name' => 'name', 'type' => 'string', 'size' => 30, 'scale' => 0, 'minimum' => 3,'format' => 'alpha','index' => 'unique', 'search' => true, 'filter' => true],
                ['name' => 'price','maximum' => 10,'type' => 'decimal', 'size' => 10, 'scale' => 2],
            ],
        ]);
        $folder = $this->root . '/modules/StudioExample';
        require $folder . '/Http/Records.php';
        require $folder . '/Commands/StudioExampleCommand.php';
        $app = $this->application([
            'modules' => ['paths' => [$folder]],
            'database' => ['default' => 'studio_test', 'connections' => ['studio_test' => ['dsn' => 'sqlite::memory:']]],
            'security' => ['key' => Signer::generate()],
        ])->boot();
        self::assertSame(401, $app->handle(Request::create('GET', '/studio-products'))->status());
        $db = $app->container()->get(ConnectionManager::class)->connection();
        self::assertSame('sqlite', $db->driver());
        $migration = require $folder . '/' . $paths[0];
        $migration->up($db->tables());
        $handler = $app->container()->make(App\Modules\StudioExample\Http\Records::class);
        $request = static fn(string $method, string $suffix, array $body = []) => $handler(Request::create($method, '/studio-products' . $suffix, [
            'headers' => ['Accept' => 'application/json'], 'body' => $body,
        ]));
        foreach ([['AB','5'],['Bad1','5'],['Valid','11']] as [$name,$price]) {
            self::assertSame(422, $request('POST', '', compact('name', 'price'))->status());
        }
        foreach (['First', 'Second'] as $name) {
            self::assertSame(200, $request('POST', '', ['name' => $name, 'price' => '4.20'])->status());
        }
        self::assertSame(['First'], array_column($request('GET', '?q=irs')->data(), 'name'));
        self::assertSame(['Second'], array_column($request('GET', '?filter_name=Second')->data(), 'name'));
        self::assertSame(422, $request('PUT', '?id=1', ['name' => 'Test', 'price' => '1.222'])->status());
        self::assertSame(200, $request('PUT', '?id=1', ['name' => 'Edited', 'price' => '8'])->status());
        self::assertStringContainsString('Edited', $handler(Request::create('GET', '/studio-products'))->body());
        self::assertSame(200, $request('DELETE', '?id=1')->status());
        self::assertSame(['Second'], array_column($request('GET', '')->data(), 'name'));
        $alter = $this->generate(['kind' => 'migration', 'table' => 'studio_products', 'alter' => true,
            'fields' => [['name' => 'notes', 'type' => 'string', 'size' => 80, 'nullable' => true, 'index' => 'index']]]);
        $change = require $folder . '/' . $alter[0];
        $change->up($db->tables());
        $change->down($db->tables());
        $migration->down($db->tables());
        self::assertFalse($db->tables()->exists('studio_products'));
    }

    public function test_regeneration_preserves_custom_code_and_can_be_undone(): void
    {
        $fields = [['name' => 'name', 'type' => 'string', 'size' => 60]];
        $this->generate(['crud' => true, 'table' => 'items', 'parts' => ['database', 'model'], 'fields' => $fields]);
        $dir = $this->root . '/modules/StudioExample';
        foreach (['Http/Records.php', 'Model/StudioExample.php'] as $file) {
            $text = file_get_contents("$dir/$file");
            file_put_contents("$dir/$file", substr($text, 0, strrpos($text, '}')) . "    public function custom(): void {}\n}\n");
        }
        $fields[] = ['name' => 'discount', 'type' => 'integer', 'default' => '0'];
        $request = ['module' => 'StudioExample', 'action' => 'generate', 'kind' => 'regenerate', 'fields' => $fields];
        $preview = $this->studio->handle($request);
        $applied = $this->studio->handle($request + $preview);
        self::assertCount(4, $applied['created']);
        self::assertCount(2, glob("$dir/Database/Migrations/*.php"));
        foreach (['Http/Records.php', 'Model/StudioExample.php'] as $file) {
            $text = file_get_contents("$dir/$file");
            self::assertStringContainsString('function custom()', $text);
            self::assertStringContainsString('discount', $text);
        }
        $undo = ['action' => 'generate', 'kind' => 'undo', 'revision' => $applied['revision'], 'module' => 'StudioExample'];
        $this->studio->handle($undo + $this->studio->handle($undo));
        self::assertCount(1, glob("$dir/Database/Migrations/*.php"));
        self::assertStringNotContainsString('discount', file_get_contents("$dir/Http/Records.php"));
        file_put_contents("$dir/Http/Records.php", str_replace("'name' =>", "'renamed' =>", file_get_contents("$dir/Http/Records.php")));
        $this->expectExceptionMessage('Conflict');
        $this->studio->handle($request);
    }

    public function test_zip_checks_versions_and_rolls_back_upgrades(): void
    {
        if (!class_exists(ZipArchive::class)) {
            self::markTestSkipped('Needs ZIP');
        }
        $this->generate(['parts' => ['model']]);
        $export = $this->studio->handle(['action' => 'export', 'module' => 'StudioExample']);
        $target = $this->root . '/other';
        mkdir("$target/modules", 0700, true);
        $studio = new Studio($target);
        $install = ['action' => 'generate', 'kind' => 'install', 'archive' => $export['archive'], 'module' => 'StudioExample'];
        $studio->handle($install + $studio->handle($install));
        $entry = '/modules/StudioExample/module.php';
        $old = file_get_contents($this->root . $entry);
        self::assertSame($old, file_get_contents($target . $entry));
        file_put_contents($this->root . $entry, str_replace('0.1.0', '0.2.0', $old));
        $new = $this->studio->handle(['action' => 'export', 'module' => 'StudioExample']);
        $update = ['kind' => 'upgrade', 'archive' => $new['archive']] + $install;
        $applied = $studio->handle($update + $studio->handle($update));
        self::assertStringContainsString('0.2.0', file_get_contents($target . $entry));
        $undo = ['kind' => 'undo', 'revision' => $applied['revision']] + $install;
        $studio->handle($undo + $studio->handle($undo));
        self::assertSame($old, file_get_contents($target . $entry));
        $this->expectExceptionMessage('same or newer');
        $studio->handle(['kind' => 'upgrade'] + $install);
    }

    public function test_translation_history_and_permission_registration(): void
    {
        $this->generate(['parts' => ['lang']]);
        $this->generate(['kind' => 'translation', 'locale' => 'en', 'values' => ['title' => 'New title']]);
        $module = ['module' => 'StudioExample'];
        self::assertSame(['en' => ['title' => 'New title']], $this->studio->handle(['action' => 'languages'] + $module)['languages']);
        $history = ['action' => 'history', 'file' => 'lang/en.php'] + $module;
        $version = $this->studio->handle($history)['versions'][0];
        self::assertStringContainsString('StudioExample', $this->studio->handle($history + ['revision' => $version])['content']);
        $this->generate(['kind' => 'permission', 'declare' => true, 'permission' => 'demo.view', 'role' => 'viewer', 'description' => 'View records']);
        $app = $this->application(['modules' => ['paths' => [$this->root . '/modules/StudioExample']]])->boot();
        self::assertTrue($app->container()->get(App\Engine\Auth\AccessRegistry::class)->hasRole('viewer'));
    }

    public function test_database_browser_relationships_and_sample_seeder(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Needs SQLite');
        }
        require_once __DIR__ . '/Explorer.php';
        $db = new App\Engine\Database\Connection(App\Engine\Database\ConnectionConfig::of('main', 'sqlite::memory:'));
        $db->execute('CREATE TABLE tags (id INTEGER PRIMARY KEY)');
        $paths = $this->generate(['crud' => true, 'table' => 'items', 'parts' => ['database', 'seeder'], 'sample' => true,
            'pivot' => 'tags', 'soft' => true, 'apiOnly' => true, 'split' => true, 'role' => 'item.editor',
            'fields' => [['name' => 'name', 'type' => 'string', 'size' => 50], ['name' => 'enabled', 'type' => 'boolean', 'default' => '1']]]);
        $folder = $this->root . '/modules/StudioExample';
        foreach ($paths as $path) {
            if (str_starts_with($path, 'Database/Migrations/')) {
                (require "$folder/$path")->up($db->tables());
            }
        }
        $seed = require "$folder/Database/Seeders/items.php";
        $seed->run($db);
        $seed->run($db);
        $view = Explorer::browse($db, ['table' => 'items']);
        self::assertCount(2, $view['relations']);
        self::assertCount(1, $view['rows']);
        self::assertSame('Example name', $view['rows'][0]['name']);
        self::assertArrayHasKey('deleted_at', $view['rows'][0]);
        self::assertFileDoesNotExist("$folder/Templates/index.php");
    }

    public function test_unconfirmed_mutations_cannot_start(): void
    {
        $this->expectExceptionMessage('Confirmation required');
        $this->studio->handle(['action' => 'command', 'command' => 'migrate']);
    }

    public function test_duplicate_renames_a_grouped_source_and_metadata(): void
    {
        $this->generate(['module' => 'Shop/Order', 'parts' => ['model','http','database','templates'],
            'version' => '2.1.3', 'description' => "A customer's order", 'requires' => 'Shared ^1.0']);
        $this->generate(['module' => 'Sales/OrderCopy', 'kind' => 'duplicate', 'from' => 'Shop/Order']);
        $folder = $this->root . '/modules/Sales/OrderCopy';
        self::assertStringContainsString('namespace App\\Modules\\Sales\\OrderCopy\\Model;', file_get_contents("$folder/Model/OrderCopy.php"));
        self::assertStringContainsString("->table('order_copy')", file_get_contents("$folder/Http/Index.php"));
        $metadata = Packages::metadata(file_get_contents("$folder/module.php"));
        self::assertSame('2.1.3', $metadata['version']);
        self::assertSame(['Shared' => '^1.0'], $metadata['dependencies']);
        $this->expectExceptionMessage('Requires Shared');
        Packages::check($metadata, ['Shared' => '0.9.0'], false, 'OrderCopy');
    }

    public function test_invalid_package_paths_and_unknown_commands_are_rejected(): void
    {
        $this->generate([]);
        try {
            $this->studio->handle(['action' => 'command', 'command' => 'unknown']);
            self::fail('An unrecognized command was accepted.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('Unknown command.', $error->getMessage());
        }
        if (!class_exists(ZipArchive::class)) {
            self::markTestSkipped('Needs ZIP');
        }
        $zip = new ZipArchive();
        $path = "$this->root/example.zip";
        self::assertTrue($zip->open($path, ZipArchive::CREATE));
        $zip->addFromString('../example.php', '<?php');
        $zip->close();
        $this->expectExceptionMessage('Unsupported ZIP entry');
        Packages::unpack(base64_encode(file_get_contents($path)));
    }

    public function test_type_lookup_speaks_stdio_lsp_to_the_configured_process(): void
    {
        if (DIRECTORY_SEPARATOR !== '/') {
            self::markTestSkipped('Executable fixture needs a Unix shell.');
        }
        $this->generate([]);
        $server = "$this->root/server";
        file_put_contents($server, '#!' . PHP_BINARY . "\n" . <<<'SERVER'
            <?php
            while ($header = fgets(STDIN)) {
                $size = (int) explode(':', $header, 2)[1];
                fgets(STDIN);
                $message = json_decode(stream_get_contents(STDIN, $size), true);
                if ($message['method'] === 'exit') exit;
                if (!isset($message['id'])) continue;
                $result = $message['method'] === 'textDocument/hover'
                    ? ['contents' => ['value' => 'ModuleContext']] : null;
                $response = json_encode(['id' => $message['id'], 'jsonrpc' => '2.0', 'result' => $result]);
                echo 'Content-Length: ' . strlen($response) . "\r\n\r\n" . $response;
            }
            SERVER);
        chmod($server, 0700);
        $previous = getenv('STUDIO_PHPACTOR');
        putenv('STUDIO_PHPACTOR=' . $server);
        try {
            $response = $this->studio->handle(['module' => 'StudioExample', 'file' => 'module.php',
                'action' => 'hover', 'line' => 0, 'character' => 1, 'content' => '<?php']);
            self::assertSame('ModuleContext', $response['info']);
        } finally {
            putenv($previous === false ? 'STUDIO_PHPACTOR' : 'STUDIO_PHPACTOR=' . $previous);
        }
    }
}
