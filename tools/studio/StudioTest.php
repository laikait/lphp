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

    public function test_source_moves_and_replacement_keep_backups_and_detect_concurrent_edits(): void
    {
        $this->generate([]);
        $path = "$this->root/modules/StudioExample";
        mkdir("$path/Notes");
        file_put_contents("$path/Notes/test.md", 'draft');
        file_put_contents("$path/Notes/test.txt", 'draft');
        $move = ['action'=>'generate','kind'=>'moveSources','module'=>'StudioExample','from'=>'Notes','to'=>'Archive/Notes'];
        $preview = $this->studio->handle($move);
        self::assertCount(4,$preview['files']);
        $revision = $this->studio->handle($move + $preview)['revision'];
        self::assertFileDoesNotExist("$path/Notes/test.md");
        self::assertSame('draft',file_get_contents("$path/Archive/Notes/test.md"));
        $changes = new Changes($this->root,'StudioExample');
        $restore = $changes->rollback($revision);
        $undo = $changes->apply([],$restore,array_keys($restore),'');
        $changes->apply($undo,$restore,array_keys($restore),'');
        self::assertSame('draft',file_get_contents("$path/Notes/test.md"));
        $replace = ['action'=>'generate','kind'=>'replaceSources','module'=>'StudioExample','find'=>'draft','replacement'=>'ready'];
        $preview = $this->studio->handle($replace);
        file_put_contents("$path/Notes/test.md",'draft changed');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Preview changed');
        $this->studio->handle($replace + $preview);
    }

    public function test_application_pages_generate_standalone_code_and_share_preview_rules(): void
    {
        $page = ['role'=>'manager','title'=>'Sales','path'=>'/sales','widgets'=>[],
            'forms'=>['Login'=>'/login','Recovery'=>'/forgot'],'links'=>['Home'=>'/home']];
        $this->generate(['module'=>'Office/Overview','portal'=>$page,'qualified'=>true]);
        $folder = "$this->root/modules/Office/Overview";
        require "$folder/Http/PortalLogic.php";
        require "$folder/Http/Portal.php";
        $registry = new \App\Engine\Template\TemplateRegistry();
        $registry->add('Office_Overview', "$folder/Templates");
        $manager = new \App\Engine\Template\TemplateManager($registry, new \App\Engine\Asset\AssetManager(
            new \App\Engine\Asset\AssetRegistry(), new \App\Engine\Asset\AssetResolver(), '', \App\Engine\Asset\AssetVersioning::None,
        ));
        $manager->addEngine(new \App\Engine\Template\PhpTemplateEngine());
        $cards = [];
        foreach (['Table','KPI','Bars'] as $kind) {
            $cards[] = ['title'=>$kind, 'kind'=>$kind, 'rows'=>[['team'=>'A & B','amount'=>42]]];
        }
        $html = $manager->render('@Office_Overview/index', [
            'base'=>'/app','title'=>'Sales','links'=>$page['links'],'cards'=>$cards,'account'=>false,
        ]);
        self::assertStringContainsString('A &amp; B',$html);
        self::assertStringContainsString('<strong>42</strong>',$html);
        self::assertStringContainsString('<meter max="42" value="42">',$html);
        self::assertStringContainsString('/app/home',$html);
        $rules = [
            ['left'=>'state','op'=>'Keep','right'=>'"Open','out'=>'unused'],
            ['left'=>'price','op'=>'*','right'=>'qty','out'=>'amount'],
            ['left'=>'amount','op'=>'>','right'=>'5','out'=>'band','yes'=>'large','no'=>'small'],
        ];
        $rows = [['state'=>'Open','price'=>3,'qty'=>2],['state'=>'Closed','price'=>5,'qty'=>3]];
        $result = Portal::transform($rows, $rules);
        self::assertSame('large',$result[0]['band']);
        self::assertCount(1,$result);
        self::assertSame($result, App\Modules\Office\Overview\Http\Portal::transform($rows,$rules));
        self::assertFalse($this->studio->handle(['action'=>'simulatePortal','portal'=>$page,'role'=>'guest'])['allowed']);
        $page['forms']['Register']='//example.org';
        $this->expectException(InvalidArgumentException::class);
        $this->generate(['module'=>'Other','portal'=>$page]);
    }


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

    public function test_media_optimization_and_move_preserve_originals(): void
    {
        if (!function_exists('imagewebp')) {
            self::markTestSkipped('GD with WebP required');
        }
        $input = ['action'=>'saveMedia', 'name'=>'gallery/thumb.webp',
            'data'=>'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='];
        $saved = $this->studio->handle($input);
        $image = $this->studio->handle(['action'=>'mediaPreview'] + $saved);
        self::assertStringStartsWith('data:image/webp;', $image['src']);
        $this->studio->handle(['action'=>'saveMedia','from'=>$input['name'],'name'=>'moved.webp','revision'=>$image['revision']]);
        self::assertFileDoesNotExist("$this->root/public/assets/studio/gallery/thumb.webp");
        self::assertFileExists("$this->root/public/assets/studio/moved.webp");
        $this->expectException(RuntimeException::class);
        $this->studio->handle(['name'=>'moved.webp'] + $input);
    }

    public function test_schema_designer_emits_inverse_for_existing_relationship(): void
    {
        $source = current(Schema::migration(['table'=>'orders','alter'=>true,'operation'=>'foreign','column'=>'product_id',
            'target'=>'products','onDelete'=>'restrict'], '2026_01_01_123456'));
        self::assertStringContainsString("foreign('product_id')->references('products')->onDelete('restrict')", $source);
        self::assertStringContainsString("dropForeign('product_id')", $source);
    }

    public function test_project_snapshots_restore_matching_design_and_refuse_stale_plans(): void
    {
        $draft = ['action'=>'sharedDrafts','scope'=>'template/client/main'];
        $entry = ['design'=>['blocks'=>[['type'=>'Title','text'=>'First']]]];
        $list = $this->studio->handle($draft + ['label'=>'First','data'=>$entry]);
        self::assertSame($entry, $this->studio->handle($draft + ['id'=>$list['items'][0]['id']])['data']);
        self::assertEmpty($this->studio->handle(['scope'=>'other']+$draft)['items']);
        $this->projectView('client/main', $entry['design']['blocks']);
        $file = 'client/main.studio.json';
        $hash = hash_file('sha256',"$this->root/templates/$file");
        $next = $this->projectView('client/main',[['type'=>'Title','text'=>'Second']],$hash);
        $input = ['module'=>'@templates','action'=>'generate','kind'=>'restoreFile','file'=>$file,'revision'=>$next['revision']];
        $plan = $this->studio->handle($input);
        self::assertCount(2,$plan['files']);
        self::assertSame($hash,hash('sha256',$plan['files'][$file]));
        $this->studio->handle($input+$plan);
        self::assertStringContainsString('First',file_get_contents("$this->root/templates/client/main.php"));
        $this->expectException(RuntimeException::class);
        $this->studio->handle($input+$plan);
    }

    public function test_registry_upgrades_and_provider_protocol(): void
    {
        mkdir("$this->root/tools/studio-extensions",0700,true);
        $entry = ['type'=>'module','name'=>'Projects','items'=>[['type'=>'Email','label'=>'Owner']],'version'=>1];
        file_put_contents("$this->root/tools/studio-extensions/projects.json",json_encode($entry));
        file_put_contents("$this->root/tools/studio-extensions/invalid.json",'{}');
        $data = $this->studio->handle(['action'=>'registry']);
        self::assertCount(1,$data['errors']);
        self::assertSame('Projects',$data['entries'][0]['definition']['title']);
        $provider = "$this->root/assistant";
        file_put_contents($provider, "#!" . PHP_BINARY . "\n<?php echo " . var_export(json_encode($entry), true) . ";");
        chmod($provider,0700);
        $old = getenv('STUDIO_ASSISTANT');
        try {
            putenv("STUDIO_ASSISTANT=$provider");
            self::assertSame($data['entries'][0]['definition'],$this->studio->handle(['action'=>'assist','task'=>'module','prompt'=>'Make projects']));
        } finally {
            putenv($old===false?'STUDIO_ASSISTANT':"STUDIO_ASSISTANT=$old");
        }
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
        $this->generate(['module' => 'Invoice', 'kind' => 'design', 'name' => 'card','design' => ['blocks' => []]]);
        $this->generate(['module' => 'Invoice', 'kind' => 'design', 'name' => 'base', 'design' => [
            'kind' => 'Layout', 'header' => '@Invoice/card', 'footer' => '@Invoice/card',
            'blocks' => [['type' => 'Block', 'name' => 'content']],
        ]]);
        $this->generate(['module' => 'Order', 'kind' => 'design', 'name' => 'home', 'engine' => 'twig', 'design' => [
            'extends' => '@Invoice/base', 'blocks' => [['type' => 'Require', 'reference' => '@Invoice/card']],
        ]]);
        $this->projectView('summary', [['type' => 'Component', 'reference' => '@Invoice/card']]);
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
        $layout = json_decode(file_get_contents("$this->root/templates/summary.studio.json"), true);
        $home = json_decode(file_get_contents("$folder/Order/Templates/home.studio.json"), true);
        $base = json_decode(file_get_contents("$folder/Shop/Billing/Receipt/Templates/base.studio.json"), true);
        self::assertSame('@Sales/base', $home['design']['extends']);
        self::assertSame('@Sales/card', $home['design']['blocks'][0]['reference']);
        self::assertSame('@Sales/card', $base['design']['header']);
        self::assertSame('@Sales/card', $base['design']['footer']);
        self::assertSame('@Sales/card', $layout['design']['blocks'][0]['reference']);
        self::assertSame(hash_file('sha256', "$this->root/templates/summary.php"), $layout['hash']);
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

    private function projectView(string $name, array $blocks, string $revision = ''): array
    {
        $request = ['module' => '@templates', 'action' => 'generate', 'kind' => 'design',
            'name' => $name, 'design' => compact('blocks'), 'revision' => $revision];
        return $this->studio->handle($request + $this->studio->handle($request));
    }

    public function test_project_and_module_components_render_with_real_template_manager(): void
    {
        $this->projectView('components/name', [['type' => 'Badge', 'text' => 'Hello {{title}}']]);
        $this->generate(['parts' => ['model']]);
        $this->generate(['kind' => 'design','engine' => 'twig','name' => 'components/card','design' => ['blocks' => [
            ['type' => 'Component','reference' => 'components/name','props' => 'title=record.name'],
            ['type' => 'Text','text' => 'Literal {% if value %} {{ danger|raw }} {{missing.value}}'],
            ['type' => 'Table','text' => 'label'],
            ['type' => 'List','source' => 'lines','text' => '{{item.label}}','when' => 'active'],
        ]]]);
        $blocks = [['type' => 'Component','reference' => '@StudioExample/components/card']];
        $this->projectView('client/blue/home', $blocks);
        $registry = new \App\Engine\Template\TemplateRegistry();
        $registry->add(null, "$this->root/templates", 0);
        $registry->add('StudioExample', "$this->root/modules/StudioExample/Templates");
        $manager = new \App\Engine\Template\TemplateManager($registry, new \App\Engine\Asset\AssetManager(
            new \App\Engine\Asset\AssetRegistry(), new \App\Engine\Asset\AssetResolver(), '', \App\Engine\Asset\AssetVersioning::None,
        ));
        $manager->addEngine(new \App\Engine\Template\TwigTemplateEngine($registry, debug: true));
        $manager->addEngine(new \App\Engine\Template\PhpTemplateEngine());
        $sample = ['rows' => [['label' => 'Item <1>']], 'record' => ['name' => '<Ada>'], 'lines' => [['label' => 'Example & test']], 'active' => true];
        $render = $manager->render('client/blue/home', $sample);
        self::assertStringContainsString('Literal {% if value %} {{ danger|raw }}', html_entity_decode($render));
        self::assertStringContainsString('Item &lt;1&gt;', $render);
        $preview = $this->studio->handle(['action' => 'renderDesign','design' => compact('blocks'),'sample' => $sample]);
        foreach ([$render,$preview['html']] as $html) {
            self::assertStringContainsString('Hello &lt;Ada&gt;', $html);
            self::assertStringContainsString('Example &amp; test', $html);
        }
        self::assertSame(1, substr_count($preview['html'], 'data-block='));
        $sample['active'] = false;
        self::assertStringNotContainsString('Example &amp; test', $manager->render('client/blue/home', $sample));
        $catalog = $this->studio->handle(['action' => 'viewLibrary']);
        self::assertContains('id', array_values($catalog['models'])[0]);
        self::assertContains('@StudioExample/components/card', array_column($catalog['views'], 'ref'));
        $this->expectExceptionMessage('Circular');
        $this->projectView('components/name', [['type' => 'Component','reference' => 'client/blue/home']],
            hash_file('sha256', "$this->root/templates/components/name.studio.json"));
    }

    public function test_design_conversion_round_trips_and_can_be_undone(): void
    {
        $blocks = [['type' => 'Title','text' => 'Hi {{customer.name}}']];
        $this->projectView('home', $blocks);
        $dir = "$this->root/templates";
        $php = file_get_contents("$dir/home.php");
        $layout = "$dir/home.studio.json";
        $legacy = json_decode(file_get_contents($layout), true);
        unset($legacy['engine']);
        file_put_contents($layout, json_encode($legacy));
        $request = ['action' => 'generate', 'module' => '@templates','kind' => 'design','name' => 'home','design' => compact('blocks')];
        $apply = function (array $data): array {
            $preview = $this->studio->handle($data);
            return $this->studio->handle($data + $preview);
        };
        $change = $apply($request + ['revision' => hash_file('sha256', $layout), 'engine' => 'twig']);
        self::assertFileDoesNotExist("$dir/home.php");
        self::assertStringContainsString("['customer']['name']", file_get_contents("$dir/home.twig"));
        self::assertSame('twig', json_decode(file_get_contents($layout), true)['engine']);
        $apply(['action' => 'generate', 'module' => '@templates', 'kind' => 'undo', 'revision' => $change['revision']]);
        self::assertFileDoesNotExist("$dir/home.twig");
        self::assertSame($php, file_get_contents("$dir/home.php"));
        $apply($request + ['revision' => hash_file('sha256', $layout), 'engine' => 'twig']);
        $apply($request + ['revision' => hash_file('sha256', $layout), 'engine' => 'php']);
        self::assertFileDoesNotExist("$dir/home.twig");
        self::assertSame($php, file_get_contents("$dir/home.php"));
        file_put_contents("$dir/home.twig", 'Handwritten');
        $this->expectExceptionMessage('already exists');
        $apply($request + ['revision' => hash_file('sha256', $layout), 'engine' => 'twig']);
    }

    public function test_twig_syntax_is_checked_without_rendering(): void
    {
        $this->generate(['parts' => ['templates'],'engine' => 'twig']);
        $request = ['module' => 'StudioExample','file' => 'Templates/index.twig'];
        $old = $this->studio->handle($request + ['action' => 'read']);
        self::assertTrue($this->studio->handle($request + ['action' => 'validateTwig','content' => '{{ project_helper()|project_filter }}'])['valid']);
        try {
            $this->studio->handle($request + ['action' => 'save','hash' => $old['hash'],'content' => "{% if open %}\nMissing endif"]);
            self::fail('Expected invalid syntax to be rejected.');
        } catch (\Twig\Error\SyntaxError $e) {
            self::assertStringContainsString('index.twig', $e->getMessage());
        }
        self::assertSame($old, $this->studio->handle($request + ['action' => 'read']));
    }

    public function test_nested_dashboard_layers_bind_and_render_in_both_engines(): void
    {
        $this->projectView('shared/note', [['type' => 'Text', 'text' => 'Hello {{record.name}}']]);
        $design = ['blocks' => [['type' => 'Container', 'flow' => 'Grid', 'children' => [
            ['type' => 'Metric', 'text' => '{{count}} customers', 'padding' => '16', 'fill' => '#ffffff'],
            ['type' => 'Container', 'flow' => 'Stack', 'children' => [
                ['type' => 'Chart', 'valueKey' => 'balance', 'labelKey' => 'name', 'max' => '500'],
                ['type' => 'Require', 'reference' => 'shared/note'],
            ]],
        ]]]];
        $design['blocks'][] = ['type'=>'Container','repeat'=>'rows','children'=>[
            ['type'=>'Menu','links'=>[['label'=>'Customer {{item.name}}','url'=>'/customers']]],
            ['type'=>'Text','text'=>'Amount {{item.balance}}','variants'=>['Hover'=>['weight'=>'700'],'Mobile'=>['fontSize'=>'15']]],
        ]];
        $slot = ['module'=>'@templates','action'=>'generate','kind'=>'design','name'=>'shared/wrapper','design'=>[
            'kind'=>'Layout','blocks'=>[['type'=>'Text','text'=>'Slot {{caption}}'],['type'=>'Block','name'=>'content']]]];
        $this->studio->handle($slot+$this->studio->handle($slot));
        $design['blocks'][] = ['type'=>'Component','reference'=>'shared/wrapper','props'=>'caption=record.name','slots'=>['content'=>'shared/note']];
        $design['theme'] = ['mode'=>'System','font'=>'Serif'];
        $design['mobile'] = 480;
        $design['blocks'][0]['columns'] = '3';
        $design['blocks'][] = ['type'=>'Container','flow'=>'Free','height'=>600,'children'=>[
            ['type'=>'Text','text'=>'Free','animation'=>'Rise','x'=>15,'y'=>30,'duration'=>200,'variants'=>['Hover'=>['zoom'=>110]]],
        ]];
        $record = ['name' => 'A & B','balance' => 42];
        $sample = ['record' => $record, 'rows' => [$record], 'count' => 1];
        $preview = $this->studio->handle(['action' => 'renderDesign'] + compact('design','sample'));
        self::assertStringContainsString('data-block="0.1.0"', $preview['html']);
        self::assertStringContainsString('Hello A &amp; B', $preview['html']);
        foreach (['php','twig'] as $engine) {
            $name = "dash_$engine";
            $request = ['module' => '@templates','action' => 'generate','kind' => 'design'] + compact('name','engine','design');
            $this->studio->handle($request + $this->studio->handle($request));
            $source = $this->studio->handle(['action' => 'designSource'] + compact('design','engine'));
            self::assertSame($source['source'], file_get_contents("$this->root/templates/$name.$engine"));
        }
        $registry = new \App\Engine\Template\TemplateRegistry();
        $registry->add(null, "$this->root/templates", 0);
        $manager = new \App\Engine\Template\TemplateManager($registry, new \App\Engine\Asset\AssetManager(
            new \App\Engine\Asset\AssetRegistry(), new \App\Engine\Asset\AssetResolver(), '', \App\Engine\Asset\AssetVersioning::None,
        ));
        $manager->addEngine(new \App\Engine\Template\TwigTemplateEngine($registry, debug: true));
        $manager->addEngine(new \App\Engine\Template\PhpTemplateEngine());
        foreach (['php','twig'] as $engine) {
            $html = $manager->render("dash_$engine", $sample);
            foreach (['prefers-reduced-motion:no-preference','prefers-color-scheme:dark','left:15%;top:30%', 'repeat(3,minmax', 'scale(1.1)', 'max-width:480px'] as $style) {
                self::assertStringContainsString($style, $html);
            }
            self::assertStringContainsString('Slot A &amp; B', $html);
            self::assertSame(2, substr_count($html,'Hello A &amp; B'));
            self::assertStringContainsString('Customer A &amp; B', $html);
            self::assertStringContainsString('Amount 42', $html);
            self::assertStringContainsString('font-size:15px!important', $html);
            self::assertStringContainsString('1 customers', $html);
            self::assertStringContainsString('padding:16px;', $html);
            self::assertStringContainsString('max="500" value="42"', $html);
            self::assertStringContainsString('Hello A &amp; B', $html);
            self::assertStringNotContainsString('data-block=', $html);
        }
        $views = array_column($this->studio->handle(['action' => 'viewLibrary'])['views'], 'uses', 'ref');
        self::assertSame(['shared/note','shared/wrapper'], $views['dash_php']);
        $design['blocks'][0]['children'][0]['padding'] = '101';
        $this->expectExceptionMessage('valid padding');
        $this->studio->handle(['action' => 'renderDesign'] + compact('design'));
    }

    public function test_image_catalog_previews_local_raster_assets(): void
    {
        mkdir("$this->root/public/assets/images", 0755, true);
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';
        file_put_contents("$this->root/public/assets/images/pixel.png", base64_decode($png));
        $url = '/assets/core/images/pixel.png';
        self::assertContains($url, $this->studio->handle(['action' => 'viewLibrary'])['media']);
        self::assertSame('data:image/png;base64,' . $png, $this->studio->handle(['action' => 'mediaPreview','url' => $url])['src']);
    }

    public function test_pages_extend_layouts_across_engines_and_preview_named_blocks(): void
    {
        $save = function (string $name, string $engine, array $design): void {
            $request = ['module' => '@templates', 'action' => 'generate', 'kind' => 'design'] + compact('name', 'engine', 'design');
            $this->studio->handle($request + $this->studio->handle($request));
        };
        $save('brand', 'twig', ['kind' => 'Header', 'blocks' => [['type' => 'Heading', 'text' => 'Hello {{title}}']]]);
        $save('end', 'php', ['kind' => 'Footer', 'blocks' => [['type' => 'Text', 'text' => 'End']]]);
        $save('contact', 'php', ['kind' => 'Partial', 'blocks' => [['type' => 'Text', 'text' => 'Call {{name}}']]]);
        foreach (['php' => 'twig', 'twig' => 'php'] as $layout => $page) {
            $save("outer_$layout", $page, ['kind' => 'Layout', 'blocks' => [
                ['type' => 'Heading', 'text' => 'Outer frame'],
                ['type' => 'Block', 'name' => 'content'],
            ]]);
            $save("base_$layout", $layout, ['kind' => 'Layout', 'extends' => "outer_$layout", 'header' => 'brand', 'footer' => 'end', 'blocks' => [
                ['type' => 'Block', 'name' => 'banner', 'text' => 'Fallback'],
                ['type' => 'Block', 'name' => 'content'],
                ['type' => 'Block', 'name' => 'aside', 'text' => 'Welcome {{title}}'],
            ]]);
            $design = ['extends' => "base_$layout", 'blocks' => [
                ['type' => 'Require', 'reference' => 'contact', 'props' => 'name=title'],
                ['type' => 'Title', 'text' => 'Offer {{title}}', 'region' => 'banner'],
            ]];
            $save("page_$page", $page, $design);
            $registry = new \App\Engine\Template\TemplateRegistry();
            $registry->add(null, "$this->root/templates", 0);
            $manager = new \App\Engine\Template\TemplateManager($registry, new \App\Engine\Asset\AssetManager(
                new \App\Engine\Asset\AssetRegistry(), new \App\Engine\Asset\AssetResolver(), '', \App\Engine\Asset\AssetVersioning::None,
            ));
            $manager->addEngine(new \App\Engine\Template\TwigTemplateEngine($registry, debug: true));
            $manager->addEngine(new \App\Engine\Template\PhpTemplateEngine());
            $sample = ['title' => '<Ada>', 'aside' => '<bad>'];
            $preview = $this->studio->handle(['action' => 'renderDesign'] + compact('design', 'sample'));
            foreach ([$manager->render("page_$page", $sample), $preview['html']] as $html) {
                self::assertMatchesRegularExpression('~Outer frame.*<header .*Hello &lt;Ada&gt;.*Offer &lt;Ada&gt;.*Call &lt;Ada&gt;.*Welcome &lt;Ada&gt;.*<footer .*End~s', $html);
                self::assertStringNotContainsString('Fallback', $html);
                self::assertStringNotContainsString('<bad>', $html);
            }
        }
        $design['blocks'][0]['region'] = 'missing';
        $this->expectExceptionMessage('Missing layout block');
        $save('invalid', 'php', $design);
    }

    public function test_template_set_generates_four_editable_views_in_one_change(): void
    {
        $request = ['module' => '@templates','action' => 'generate','kind' => 'templateSet','folder' => 'admin/dark',
            'title' => 'A & B','design' => ['blocks' => [['type' => 'Text','text' => 'Overview']]]];
        $plan = $this->studio->handle($request);
        self::assertCount(8, $plan['files']);
        self::assertDirectoryDoesNotExist("$this->root/templates");
        $this->studio->handle($request + $plan);
        $catalog = $this->studio->handle(['action' => 'viewLibrary']);
        self::assertSame([true,true,true,true], array_column($catalog['views'], 'editable'));
        $page = json_decode(file_get_contents("$this->root/templates/admin/dark/home.studio.json"), true);
        $preview = $this->studio->handle(['action' => 'renderDesign','design' => $page['design']]);
        self::assertStringContainsString('© A &amp; B', $preview['html']);
        self::assertStringContainsString('Overview', $preview['html']);
        $this->expectExceptionMessage('view exists');
        $this->studio->handle($request);
    }

    public function test_project_view_revisions_work_without_modules(): void
    {
        $this->projectView('welcome', [['type' => 'Text','text' => 'Before']]);
        $base = ['module' => '@templates'];
        $doc = $this->studio->handle($base + ['action' => 'read','file' => 'welcome.studio.json']);
        $result = $this->projectView('welcome', [['type' => 'Text','text' => 'After']], $doc['hash']);
        $items = $this->studio->handle($base + ['action' => 'backups'])['items'];
        self::assertContains($result['revision'], array_column($items, 'revision'));
        $undo = $base + ['action' => 'generate','kind' => 'undo','revision' => $result['revision']];
        $this->studio->handle($undo + $this->studio->handle($undo));
        self::assertStringContainsString('Before', file_get_contents("$this->root/templates/welcome.php"));
        $this->expectExceptionMessage('changed outside');
        $this->projectView('welcome', [], 'stale');
    }

    public function test_custom_templates_are_referenced_without_executing_or_replacing_them(): void
    {
        mkdir("$this->root/templates");
        file_put_contents("$this->root/templates/header.php", '<?php throw new Exception();');
        file_put_contents("$this->root/templates/footer.twig", '<footer />');
        $blocks = [['type' => 'Component','reference' => 'header'],['type' => 'Component','reference' => 'footer']];
        $html = $this->studio->handle(['action' => 'renderDesign','design' => compact('blocks')])['html'];
        self::assertSame(2, substr_count($html, 'Runtime view'));
        $this->projectView('admin/dashboard', $blocks);
        $this->expectExceptionMessage('already exists');
        $this->projectView('footer', []);
    }

    public function test_project_view_paths_are_confined_to_view_directories(): void
    {
        mkdir("$this->root/templates");
        symlink("$this->root/modules", "$this->root/templates/external");
        foreach (['../welcome','assets/code','client/blue/assets/index','external/home','client//home','a.php','/home'] as $path) {
            try {
                $this->projectView($path, []);
                self::fail('Accepted ' . $path);
            } catch (InvalidArgumentException|RuntimeException $e) {
                self::assertNotEmpty($e->getMessage());
            }
        }
        unlink("$this->root/templates/external");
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

    public function test_regeneration_updates_only_assets_matching_saved_fingerprints(): void
    {
        $fields = [['name'=>'label','type'=>'string','size'=>60]];
        $this->generate(['table'=>'examples','crud'=>true,'fields'=>$fields,'parts'=>['database','templates','http']]);
        $dir = "$this->root/modules/StudioExample";
        $path = 'assets/js/records.js';
        $original = file_get_contents("$dir/$path");
        $config = json_decode(file_get_contents("$dir/builder.json"), true);
        self::assertSame(hash('sha256',$original), $config['generated'][$path]);
        file_put_contents("$dir/$path", '// earlier');
        $config['generated'][$path] = hash('sha256','// earlier');
        file_put_contents("$dir/builder.json",json_encode($config));
        $this->generate(['kind'=>'regenerate','fields'=>$fields,'blueprintHash'=>hash_file('sha256',"$dir/builder.json")]);
        self::assertSame($original,file_get_contents("$dir/$path"));
        file_put_contents("$dir/$path",'// custom');
        $fields[0]['label']='Product name';
        $this->generate(['kind'=>'regenerate','fields'=>$fields,'blueprintHash'=>hash_file('sha256',"$dir/builder.json")]);
        self::assertSame('// custom',file_get_contents("$dir/$path"));
        self::assertContains($path,$this->studio->handle(['action'=>'index'])['catalog']['StudioExample']['customized']);
    }

    public function test_queue_worker_delivers_webhook_to_local_test_receiver(): void
    {
        $port = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($port, false);
        fclose($port);
        $receiver = "$this->root/receiver.php";
        file_put_contents($receiver, <<<'PHP'
<?php
file_put_contents(__DIR__.'/received.json', json_encode([$_SERVER['HTTP_IDEMPOTENCY_KEY'],json_decode(file_get_contents('php://input'),true)]));
http_response_code(202);
PHP);
        $process = proc_open([PHP_BINARY,'-S',$address,$receiver],[['pipe','r'],['file',"$this->root/server.log",'a'],['redirect',1]],$pipes,$this->root);
        try {
            for ($i=0;$i<100;$i++) {
                if ($socket = @stream_socket_client("tcp://$address",timeout:0.2)) {
                    fclose($socket);
                    break;
                }
                usleep(20000);
            }
            $file = "$this->root/Job.php";
            file_put_contents($file,str_replace('{{ns}}','StudioReceiver',file_get_contents(__DIR__.'/webhook.stub')));
            require $file;
            $app = $this->application(['queue'=>['store'=>'memory'],'security'=>['key'=>Signer::generate()]])->boot();
            $container=$app->container();
            $queue=$container->get(App\Engine\Queue\Queue::class);
            $transport = new class($address) implements App\Engine\Http\Client\Transport {
                public function __construct(private string $address) {}
                public function send(App\Engine\Http\Client\ClientRequest $request): App\Engine\Http\Client\ClientResponse
                {
                    if ($request->url!=='https://example.org/events') throw new RuntimeException('Unexpected destination.');
                    $local = new App\Engine\Http\Client\ClientRequest($request->method,"http://$this->address/events",$request->headers,$request->body);
                    return (new App\Engine\Http\Client\StreamTransport())->send($local);
                }
            };
            $container->instance(App\Engine\Http\Client\Client::class,new App\Engine\Http\Client\Client(transport:$transport,resolve:static fn()=>['93.184.216.34']));
            mkdir("$this->root/system",0700,true);
            $container->instance(App\Engine\Core\Application::class,new App\Engine\Core\Application($container,$app->context(),$this->root));
            $event=['id'=>42,'field'=>'status','value'=>'Done','table'=>'tasks'];
            $queue->push(new StudioReceiver\Jobs\StudioWebhook('https://example.org/events',$event,'demo-delivery'));
            $worker=$container->get(App\Engine\Queue\Worker::class);
            self::assertSame(App\Engine\Queue\JobOutcome::Completed,$worker->runOnce(App\Engine\Queue\WorkerOptions::once()));
            self::assertSame(['demo-delivery',$event],json_decode(file_get_contents("$this->root/received.json"),true));
            self::assertSame(0,$queue->pending());
            self::assertFileExists("$this->root/system/Logs/studio-workflows.jsonl");
        } finally {
            fclose($pipes[0]);
            proc_terminate($process);
            proc_close($process);
        }
    }

    public function test_application_package_preserves_dependencies_and_locked_approvals(): void
    {
        $item=['name'=>'Orders','fields'=>[
            ['name'=>'title','type'=>'string','size'=>60],
            ['name'=>'approval','type'=>'string','size'=>80,'widget'=>'select','editable'=>false,'choices'=>'Pending,Approved','default'=>'Pending'],
        ],'rules'=>[['event'=>'button','role'=>'manager','label'=>'Approve','approval'=>true,'target'=>'approval','when'=>'approval','equals'=>'Pending','value'=>'Approved']]];
        $group='Commerce';
        $plan=$this->studio->handle(['action'=>'assemble','group'=>$group,'members'=>[$item,['name'=>'Clients','requires'=>'Orders']+$item],'engine'=>'twig']);
        self::assertDirectoryDoesNotExist("$this->root/modules/Commerce");
        self::assertStringContainsString('Commerce_Orders',$plan['files']['Clients/module.php']);
        self::assertStringContainsString('Action access denied',$plan['files']['Orders/Http/Records.php']);
        $this->studio->handle(['action'=>'installGroup','group'=>$group,'archive'=>$plan['archive'],'apply'=>$plan['apply']]);
        self::assertFileExists("$this->root/modules/Commerce/Orders/Templates/index.twig");
        self::assertSame('Commerce_Clients',$this->studio->handle(['action'=>'list'])['ids']['Commerce/Clients']);
    }

    public function test_queries_and_bounded_scheduled_transitions(): void
    {
        require_once __DIR__.'/Explorer.php';
        require_once __DIR__.'/DataWorkbench.php';
        $manager=new ConnectionManager([App\Engine\Database\ConnectionConfig::of('test','sqlite::memory:')],'test');
        $db=$manager->connection();
        $db->execute('CREATE TABLE sample_items (id INTEGER PRIMARY KEY, owner INTEGER, state TEXT, price INTEGER, quantity INTEGER, password TEXT)');
        $db->execute('CREATE TABLE teams (id INTEGER PRIMARY KEY, title TEXT)');
        $db->execute("INSERT INTO teams VALUES (1,'Sales')");
        $db->execute("INSERT INTO sample_items VALUES (1,1,'Open',12,2,NULL),(2,1,'Open',8,3,NULL),(3,1,'Closed',7,5,NULL)");
        $plan=['table'=>'sample_items','join'=>'teams','left'=>'sample_items.owner','right'=>'teams.id','columns'=>['teams.title'],
            'aggregate'=>'SUM','operation'=>'*','measure'=>'sample_items.price','operand'=>'sample_items.quantity',
            'filters'=>[['column'=>'sample_items.state','op'=>'=','value'=>'Open']]];
        $result=DataWorkbench::run($db,$plan);
        self::assertSame([['teams.title'=>'Sales','SUM'=>48]],$result['rows']);
        self::assertStringNotContainsString('Open',$result['sql']);
        $compiled = DataWorkbench::run($db, $plan, true);
        self::assertSame(48, (int) $db->select($compiled["sql"],$compiled["bindings"])[0]["metric1"]);
        $fields=[['name'=>'state','type'=>'string','size'=>40,'widget'=>'select','choices'=>'Open,Closed']];
        $this->generate(['fields'=>$fields,'table'=>'sample_items','parts'=>['database','http','templates'],'crud'=>true]);
        $this->generate(['kind'=>'scheduleBatch','column'=>'state','from'=>'Open','to'=>'Closed','limit'=>1,'cron'=>'0 8 * * *','job'=>'CloseBatch']);
        require "$this->root/modules/StudioExample/Jobs/CloseBatch.php";
        $hooks=new App\Engine\Hook\HookEngine();
        (new App\Modules\StudioExample\Jobs\CloseBatch())->handle($manager,$hooks);
        self::assertSame(1,$db->table('sample_items')->where('state','Open')->count());
        self::assertSame(1,$hooks->didCount('studio.sample_items.CloseBatch'));
        $this->expectException(InvalidArgumentException::class);
        DataWorkbench::run($db,['columns'=>['sample_items.password']]+$plan);
    }

    public function test_linked_palette_keeps_project_and_module_colors_in_sync(): void
    {
        $design=['accent'=>'#213a86','projectPalette'=>true,'blocks'=>[['type'=>'Heading','accentText'=>true,'text'=>'Sales']]];
        $request=['action'=>'generate','module'=>'@templates','kind'=>'palette','design'=>$design];
        $this->studio->handle($request+$this->studio->handle($request));
        $preview=$this->studio->handle(['action'=>'renderDesign','sample'=>[],'design'=>$design]);
        self::assertStringContainsString('--studio-accent:#213a86',$preview['html']);
        foreach (['php','twig'] as $engine) {
            $result=$this->studio->handle(['action'=>'generate','kind'=>'design','module'=>'@templates','engine'=>$engine,'name'=>'client/palette','design'=>$design]);
            self::assertStringContainsString('studio-palette.css',$result['files']["client/palette.$engine"]);
        }
    }

    public function test_navigation_uses_explicit_permission_flags(): void
    {
        $design=['blocks'=>[['type'=>'Menu','navigation'=>'Sidebar','links'=>[
            ['label'=>'Home','url'=>'/'],['label'=>'Staff','url'=>'/staff','permission'=>'staff.view'],
        ]]]];
        self::assertStringNotContainsString('Staff',ViewDesigner::render($design,[]));
        self::assertStringContainsString('Staff',ViewDesigner::render($design,['permissions'=>['staff.view'=>true]]));
        foreach(['php','twig'] as $engine){
            $input=['action'=>'generate','kind'=>'design','module'=>'@templates','name'=>'client/menu_'.$engine,'engine'=>$engine,'design'=>$design];
            $plan=$this->studio->handle($input);
            self::assertStringContainsString('staff.view',$plan['files']["client/menu_$engine.$engine"]);
        }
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

    public function test_record_pages_and_policies_run_in_php_and_twig(): void
    {
        $modules = [];
        $paths = [];
        $fields = [
            ['name'=>'title','type'=>'string','size'=>60],
            ['name'=>'region','type'=>'string','size'=>30,'widget'=>'select','choices'=>'East,West','nullable'=>true],
            ['name'=>'city','type'=>'string','size'=>30,'widget'=>'select','choices'=>'A,B','dependsOn'=>'region','choiceParents'=>['East','West'],'nullable'=>true],
            ['name'=>'lines','type'=>'text','widget'=>'rows','rowKeys'=>'item, quantity','nullable'=>true],
            ['name'=>'comment','type'=>'string','size'=>100,'nullable'=>true,'requiredWhen'=>'title=Other','errorText'=>'Please specify'],
            ['name'=>'notes','type'=>'string','size'=>100,'nullable'=>true,'writeRole'=>'reviewer','detail'=>false],
            ['name'=>'status','type'=>'string','size'=>20,'choices'=>'New,Done','widget'=>'select'],
        ];
        $pages = ['list'=>['title'=>'All tickets'], 'edit'=>['title'=>'Edit ticket','order'=>['status','title']], 'detail'=>['title'=>'Read ticket']];
        $rules = [
            ['event'=>'create','when'=>'title','equals'=>'Done','target'=>'status','value'=>'Done','otherwise'=>'New','hook'=>'completed','webhook'=>'https://example.org/events','recipient'=>'42','email'=>'staff@example.com','subject'=>'Done','delay'=>60],
            ['event'=>'button','role'=>'reviewer','label'=>'Approve','target'=>'status','value'=>'Done'],
        ];
        foreach (['php','twig'] as $engine) {
            $module = 'StudioPages' . ucfirst($engine);
            $modules[$engine] = "$this->root/modules/$module";
            $paths[$engine] = $this->generate(compact('engine','module','fields') + ['table'=>'tickets_' . $engine,
                'parts'=>['database','templates','http'], 'crud'=>true, 'screen'=>compact('pages','rules') + ['tableTools'=>true,'reports'=>true]]);
            require "$modules[$engine]/Http/Records.php";
            require "$modules[$engine]/Jobs/StudioWebhook.php";
        }
        $app = $this->application(['modules'=>['paths'=>array_values($modules)],
            'database'=>['default'=>'studio_test','connections'=>['studio_test'=>['dsn'=>'sqlite::memory:']]],
            'queue'=>['store'=>'memory'],
            'security'=>['key'=>Signer::generate()]])->boot();
        $db = $app->container()->get(ConnectionManager::class)->connection();
        (require glob(dirname(__DIR__, 2) . '/engine/Notifications/Database/Migrations/*.php')[0])->up($db->tables());
        $auth = $app->container()->get(App\Engine\Auth\AuthManager::class);
        foreach ($modules as $engine=>$folder) {
            (require $folder . '/' . $paths[$engine][0])->up($db->tables());
            $handler = $app->container()->make('App\\Modules\\StudioPages' . ucfirst($engine) . '\\Http\\Records');
            $request = static fn($method, $query='', $body=[])=>$handler(Request::create($method, '/tickets-' . $engine . $query, ['body'=>$body]));
            $auth->login(new App\Engine\Auth\Identity('1','User', ['editor']));
            $body = ['title'=>'Other','status'=>'Done'];
            self::assertSame('Please specify', $request('POST','',$body)->data()['error']);
            $body['comment'] = 'Details';
            self::assertSame(422, $request('POST','',$body+['region'=>'East','city'=>'B'])->status());
            self::assertSame(422, $request('POST','',$body+['lines'=>[['wrong'=>1]]])->status());
            $body += ['region'=>'West','city'=>'B','lines'=>[['item'=>'Book','quantity'=>2]]];
            self::assertSame(403, $request('POST','',$body+['notes'=>'test'])->status());
            self::assertSame(303, $request('POST','',$body)->status());
            self::assertSame('New', $db->table("tickets_$engine")->first()['status']);
            $index = $request('GET')->body();
            self::assertStringContainsString('data-cell="Other"', $index);
            self::assertStringContainsString('data-key="status"', $index);
            self::assertStringContainsString('data-table-tools', $index);
            self::assertStringContainsString('data-reports', $index);
            $xlsx = $request('GET','?_download=xlsx')->body();
            self::assertStringStartsWith('PK', $xlsx);
            $path = "$this->root/report.xlsx";
            file_put_contents($path,$xlsx);
            $upload = new App\Engine\Http\UploadedFile($path, 'records.xlsx', null, strlen($xlsx));
            $decoded = $handler(Request::create('POST','/', ['body'=>['_studio_sheet'=>'preview'],'files'=>['_workbook'=>$upload]]));
            self::assertSame('Other', $decoded->data()['rows'][1][1]);
            self::assertStringStartsWith('%PDF', $request('GET','?_download=pdf')->body());
            $namespace = 'App\\Modules\\StudioPages' . ucfirst($engine);
            $route = MappedApi::route(['module'=>'StudioPages'.ucfirst($engine),'moduleId'=>'StudioPages'.ucfirst($engine),'method'=>'GET',
                'handler'=>'ListApi','mapping'=>['title'=>'subject'],'path'=>'/api/items','rate'=>'60/1m'], new Changes($this->root, 'StudioPages'.ucfirst($engine)));
            $code = MappedApi::handler($namespace, $route, ['title'=>'subject']);
            file_put_contents("$folder/Http/ListApi.php", $code);
            require "$folder/Http/ListApi.php";
            $api = $app->container()->make($namespace . '\\Http\\ListApi');
            self::assertSame([['subject'=>'Other']], $api(Request::create('GET','/api/items'))->data());
            self::assertStringContainsString('All tickets', $index);
            self::assertStringContainsString('screen=detail', $index);
            self::assertStringNotContainsString('name="title"', $index);
            self::assertStringContainsString('name="title"', $request('GET','?screen=create')->body());
            self::assertSame(422, $request('GET','?screen=edit')->status());
            $detail = $request('GET','?screen=detail&id=1')->body();
            self::assertStringContainsString('Read ticket', $detail);
            self::assertStringNotContainsString('>notes<', $detail);
            $edit = $request('GET','?screen=edit&id=1')->body();
            self::assertStringContainsString('Edit ticket', $edit);
            self::assertStringContainsString('data-options=', $edit);
            self::assertStringContainsString('Book', $edit);
            self::assertLessThan(strpos($edit, 'name="title"'), strpos($edit, 'name="status"'));
            self::assertStringNotContainsString('name="notes"', $edit);
            self::assertStringNotContainsString('Approve', $edit);
            $auth->login(new App\Engine\Auth\Identity('2','Supervisor', ['reviewer']));
            $edit = $request('GET','?screen=edit&id=1')->body();
            self::assertStringContainsString('name="notes"', $edit);
            self::assertSame(1,preg_match('/name="_studio_action" value="([a-f0-9]+)"/', $edit, $match));
            $auth->login(new App\Engine\Auth\Identity('1','User', ['editor']));
            self::assertSame(403,$request('PUT','?id=1',['_studio_action'=>$match[1]])->status());
            $mapping = array_combine(array_column($fields,'name'),array_column($fields,'name'));
            $mapping['title']='subject';
            $code = MappedApi::handler($namespace, ['method'=>'POST','handler'=>'ReceiveApi','responseKey'=>'ticketId'], $mapping);
            file_put_contents("$folder/Http/ReceiveApi.php", $code);
            require "$folder/Http/ReceiveApi.php";
            $receive = $app->container()->make($namespace . '\\Http\\ReceiveApi');
            $payload = json_encode(['subject'=>'Request','status'=>'New','lines'=>[['item'=>'Pen','quantity'=>1]]]);
            self::assertSame(['ticketId'=>2],$receive(Request::create('POST','/api/items',['body'=>$payload]))->data());
            self::assertSame('Request',$db->table("tickets_$engine")->where('id',2)->first()['title']);
            $queue = $app->container()->get(App\Engine\Queue\Queue::class);
            $pending = $queue->pending();
            $hooks = $app->container()->get(App\Engine\Hook\HookEngine::class);
            $before = $db->table('starter_notifications')->count();
            self::assertSame(303,$request('POST','',['title'=>'Done','status'=>'New'])->status());
            self::assertSame(1, $hooks->didCount("studio.tickets_$engine.completed"));
            self::assertSame($before + 1, $db->table('starter_notifications')->count());
            self::assertSame($pending + 2, $queue->pending());
            $fake = (new App\Engine\Http\Client\FakeTransport())->push(202);
            $http = new App\Engine\Http\Client\Client(transport:$fake,resolve:static fn()=>['93.184.216.34']);
            $job = $namespace . '\\Jobs\\StudioWebhook';
            $sandbox = new App\Engine\Core\Application($app->container(), $app->context(), $this->root);
            if (!is_dir("$this->root/system/Logs")) mkdir("$this->root/system/Logs",0700,true);
            (new $job('https://example.org/events',['id'=>3,'field'=>'status'],'demo'))->handle($http,$sandbox);
            self::assertCount(1,$fake->sent());
            self::assertStringContainsString('delivered',file_get_contents("$this->root/system/Logs/studio-workflows.jsonl"));
            $module = 'StudioPages'.ucfirst($engine);
            $this->generate(['kind'=>'scheduleReport', 'module'=>$module, 'job'=>'DailyReport','column'=>'status',
                'value'=>'Done','cron'=>'0 9 * * *','zone'=>'Asia/Dhaka','email'=>'']);
            require "$folder/Jobs/DailyReport.php";
            $class = $namespace . '\\Jobs\\DailyReport';
            (new $class())->handle($app->container()->get(ConnectionManager::class), $hooks, $app->container()->get(App\Engine\Mail\Mailer::class));
            self::assertSame(1, $hooks->didCount("studio.tickets_$engine.DailyReport"));
        }
    }

    public function test_template_package_review_restore_and_draft_overlay(): void
    {
        $this->projectView('shared/footer', [['type'=>'Text','text'=>'Saved footer']]);
        $design = ['blocks'=>[
            ['type'=>'Menu','links'=>[['label'=>'Invoices','url'=>'/billing']]],
            ['type'=>'Container','repeat'=>'rows','children'=>[['type'=>'Text','text'=>'{{item.title}}',
                'variants'=>['Mobile'=>['fontSize'=>'14'],'Hover'=>['fill'=>'#fffaaa']]]]],
            ['type'=>'Require','reference'=>'shared/footer'],
        ]];
        $this->projectView('home',$design['blocks']);
        $package = $this->studio->handle(['action'=>'exportViews','name'=>'home']);
        self::assertCount(2,$package['views']);
        $preview = $this->studio->handle(['action'=>'renderDesign','design'=>$design,'sample'=>['rows'=>[['title'=>'A&B'],['title'=>'Second']]],
            'drafts'=>[['ref'=>'shared/footer','design'=>['blocks'=>[['type'=>'Text','text'=>'Local footer']]]]]]);
        foreach (['A&amp;B','Second','Local footer','/billing','data-device="Mobile"'] as $expected) {
            self::assertStringContainsString($expected,$preview['html']);
        }
        self::assertStringContainsString('Saved footer',file_get_contents("$this->root/templates/shared/footer.php"));
        mkdir("$this->root/import/modules",0755,true);
        $target = new Studio("$this->root/import");
        $input = ['action'=>'generate','module'=>'@templates','kind'=>'installViews','bundle'=>$package];
        $plan = $target->handle($input);
        self::assertCount(4,$plan['files']);
        self::assertDirectoryDoesNotExist("$this->root/import/templates");
        $result = $target->handle($input+$plan);
        self::assertStringContainsString('@media(max-width:540px)',file_get_contents("$this->root/import/templates/home.php"));
        $undo = ['action'=>'generate','module'=>'@templates','kind'=>'undo','revision'=>$result['revision']];
        $target->handle($undo+$target->handle($undo));
        self::assertFileDoesNotExist("$this->root/import/templates/home.php");
        self::assertFileDoesNotExist("$this->root/import/templates/shared/footer.php");
    }

    public function test_visual_relationship_formulas_workflows_and_actions_run_together(): void
    {
        $base = ['crud' => true, 'parts' => ['database', 'http', 'templates']];
        $customers = $this->generate($base + ['module' => 'StudioClients', 'table' => 'studio_clients', 'role' => 'clients.editor',
            'soft' => true, 'fields' => [['type' => 'string','size' => 80,'name' => 'name']]]);
        $this->generate(['module' => 'StudioClients', 'kind' => 'design', 'name' => 'frame', 'design' => [
            'kind' => 'Layout', 'blocks' => [['type' => 'Heading', 'text' => 'Customer workspace'], ['type' => 'Block', 'name' => 'content']],
        ]]);
        $link = ['id' => 'StudioClients', 'table' => 'studio_clients', 'display' => 'name', 'soft' => true, 'split' => false];
        $fields = [
            ['name' => 'available', 'width' => 'Half', 'badge' => true, 'type' => 'boolean', 'widget' => 'toggle', 'nullable' => true],
            ['name' => 'featured', 'type' => 'boolean', 'widget' => 'checkbox', 'nullable' => true],
            ['name' => 'client_id','type' => 'bigInteger','widget' => 'relation','references' => 'studio_clients','relation' => $link],
            ['name' => 'quantity','type' => 'integer'],
            ['name' => 'price','type' => 'decimal','size' => 12, 'scale' => 2],
            ['name' => 'tax','type' => 'decimal','size' => 12,'scale' => 2,'nullable' => true,'editable' => false,
                'formula' => ['left' => 'total','op' => '%','right' => '5']],
            ['name' => 'total','type' => 'decimal','size' => 12,'scale' => 2,'nullable' => true,'editable' => false,
                'formula' => ['left' => 'quantity','op' => '*','right' => 'price']],
            ['name' => 'status','type' => 'string','size' => 30,'widget' => 'select','choices' => 'Open,Pending,Paid'],
        ];
        $rules = [
            ['event' => 'create','when' => 'status','equals' => 'Open','target' => 'status','value' => 'Pending'],
            ['event' => 'create','when' => 'quantity','comparison' => 'above','equals' => '2','target' => 'featured','value' => '1'],
            ['event' => 'button','label' => 'Mark paid','when' => 'status','equals' => 'Pending','target' => 'status','value' => 'Paid'],
        ];
        $sales = $this->generate($base + ['engine' => 'twig', 'module' => 'StudioSales', 'table' => 'studio_sales', 'fields' => $fields,
            'pivot' => 'studio_clients','pivotLink' => $link,'requires' => 'StudioClients', 'screen' => ['grid' => true, 'pageLayout' => '@StudioClients/frame'] + compact('rules'),
            'methods' => ['get','post','put'], 'split' => true, 'readerRole' => 'sales.reader']);
        $clients = "$this->root/modules/StudioClients";
        $orders = "$this->root/modules/StudioSales";
        require "$orders/Http/Records.php";
        $app = $this->application([
            'modules' => ['paths' => [$clients, $orders]],
            'database' => ['default' => 'studio_test', 'connections' => ['studio_test' => ['dsn' => 'sqlite::memory:']]],
            'security' => ['key' => Signer::generate()],
        ])->boot();
        $db = $app->container()->get(ConnectionManager::class)->connection();
        self::assertSame('sqlite', $db->driver());
        (require "$clients/$customers[0]")->up($db->tables());
        (require "$orders/$sales[0]")->up($db->tables());
        (require "$orders/$sales[1]")->up($db->tables());
        $db->table('studio_clients')->insert(['name' => 'Alice & Bob']);
        $handler = $app->container()->make(App\Modules\StudioSales\Http\Records::class);
        $send = static fn(string $method, array $body) => $handler(Request::create($method, '/studio-sales' . ($method === 'PUT' ? '?id=1' : ''), [
            'headers' => ['Accept' => 'application/json'], 'body' => $body,
        ]));
        $data = ['available' => '0','featured' => '0','client_id' => '1','price' => '1.10','quantity' => '3','total' => '999','status' => 'Open'];
        self::assertSame(403, $send('POST', $data)->status());
        $app->container()->get(App\Engine\Auth\AuthManager::class)->login(new App\Engine\Auth\Identity('1', 'Test', ['clients.editor']));
        self::assertSame(422, $send('POST', ['client_id' => '999'] + $data)->status());
        self::assertSame(200, $send('POST', $data)->status());
        $row = $db->table('studio_sales')->first();
        self::assertSame(200,$send('PUT',['_link'=>'attach','_related'=>'1'])->status());
        self::assertSame(200,$send('PUT',['_link'=>'attach','_related'=>'1'])->status());
        self::assertCount(1,$db->table('studio_sales_studio_clients')->get());
        self::assertStringContainsString('✓ Alice &amp; Bob',$handler(Request::create('GET','/studio-sales'))->body());
        self::assertSame(200,$send('PUT',['_link'=>'detach','_related'=>'1'])->status());
        self::assertCount(0,$db->table('studio_sales_studio_clients')->get());
        self::assertSame('Pending', $row['status']);
        self::assertEquals(0, $row['available']);
        self::assertEquals(1, $row['featured']);
        self::assertEquals(3.30, $row['total']);
        self::assertEquals(0.17, $row['tax']);
        $html = $handler(Request::create('GET', '/studio-sales'))->body();
        self::assertStringContainsString('Customer workspace', $html);
        self::assertStringContainsString('class="record-Half"', $html);
        self::assertStringContainsString('border-radius:12px;padding:2px 8px', $html);
        self::assertStringContainsString('css/switch.css', $html);
        self::assertMatchesRegularExpression('/type="checkbox" role="switch" name="available"/', $html);
        self::assertMatchesRegularExpression('/type="checkbox"\s+name="featured"/', $html);
        self::assertStringNotContainsString('>Delete</button>', $html);
        self::assertStringContainsString('>Update</button>', $html);
        self::assertStringContainsString('Alice &amp; Bob', $html);
        self::assertStringContainsString('Mark paid', $html);
        self::assertSame(1, preg_match('/name="_studio_action" value="([a-f0-9]+)"/', $html, $match));
        $body = ['_studio_action' => $match[1], 'price' => '900'];
        self::assertSame(200, $send('PUT', $body)->status());
        self::assertSame(409, $send('PUT', $body)->status());
        self::assertSame(422, $send('PUT', ['_studio_action' => 'missing'])->status());
        $row = $db->table('studio_sales')->first();
        self::assertSame('Paid', $row['status']);
        self::assertEquals(1.10, $row['price']);
        $db->table('studio_clients')->where('id', 1)->update(['deleted_at' => '2026-01-01 12:00:00']);
        self::assertSame(422, $send('POST', $data)->status());
    }

    public function test_visual_formula_cycles_are_rejected_before_writing(): void
    {
        $this->expectExceptionMessage('Circular formula');
        $this->generate(['crud' => true, 'table' => 'items','parts' => ['database','http','templates'],'fields' => [
            ['name' => 'total','type' => 'decimal','size' => 12,'scale' => 2,'nullable' => true,'editable' => false,
                'formula' => ['left' => 'total','op' => '*','right' => '2']],
        ]]);
    }

    public function test_crud_boots_and_updates_only_the_selected_row(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Needs SQLite');
        }
        $this->generate(['module' => 'WorkspaceFrame']);
        $this->generate(['module' => 'WorkspaceFrame', 'kind' => 'design', 'engine' => 'twig', 'name' => 'main', 'design' => [
            'kind' => 'Layout', 'blocks' => [['type' => 'Heading', 'text' => 'Product workspace'], ['type' => 'Block', 'name' => 'content']],
        ]]);
        $paths = $this->generate([
            'screen' => ['grid' => true,'pageLayout' => '@WorkspaceFrame/main','title' => 'A & B','pageSize' => 10,'sort' => 'name','direction' => 'desc','view' => ':summary'],
            'crud' => true, 'table' => 'studio_products', 'parts' => ['database', 'http', 'templates', 'command', 'seeder'],
            'fields' => [
                ['name' => 'available', 'width' => 'Half', 'badge' => true, 'type' => 'boolean', 'widget' => 'toggle', 'nullable' => true],
                ['name' => 'featured', 'type' => 'boolean', 'widget' => 'checkbox', 'nullable' => true],
                ['name' => 'name', 'type' => 'string', 'size' => 30, 'scale' => 0, 'minimum' => 3,'format' => 'alpha','index' => 'unique', 'search' => true, 'filter' => true],
                ['name' => 'price','maximum' => 10,'type' => 'decimal', 'size' => 10, 'scale' => 2],
            ],
        ]);
        $folder = $this->root . '/modules/StudioExample';
        require $folder . '/Http/Records.php';
        require $folder . '/Commands/StudioExampleCommand.php';
        $app = $this->application([
            'modules' => ['paths' => [$folder, "$this->root/modules/WorkspaceFrame"]],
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
        self::assertSame(['Second','First'], array_column($request('GET', '')->data(), 'name'));
        $html = $handler(Request::create('GET', '/studio-products'))->body();
        self::assertStringContainsString('class="record-Half"', $html);
        self::assertStringContainsString('border-radius:12px;padding:2px 8px', $html);
        self::assertStringContainsString('css/switch.css', $html);
        self::assertMatchesRegularExpression('/type="checkbox" role="switch" name="available"/', $html);
        self::assertMatchesRegularExpression('/type="checkbox"\s+name="featured"/', $html);
        self::assertStringContainsString('Product workspace', $html);
        self::assertStringContainsString('A &amp; B', $html);
        self::assertStringContainsString('Page 1 · 2 records', $html);
        self::assertStringContainsString('>First</td>', $html);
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

    public function test_endpoint_edits_keep_custom_code_and_reject_changed_registrations(): void
    {
        $fields = [['type' => 'string','size' => 80,'name' => 'title']];
        $this->generate(['crud' => true, 'table' => 'pages', 'parts' => ['database','http','templates'],
            'role' => 'pages.editor', 'split' => true, 'fields' => $fields]);
        $folder = "$this->root/modules/StudioExample";
        $entry = "$folder/module.php";
        file_put_contents($entry, "\n// Custom code\n", FILE_APPEND);
        $edit = function (array $methods) use ($folder, $fields): void {
            $this->generate(['kind' => 'regenerate', 'fields' => $fields, 'methods' => $methods,
                'readerRole' => 'pages.reader', 'screen' => ['grid' => true],
                'blueprintHash' => hash_file('sha256', "$folder/builder.json")]);
        };
        $edit(['get']);
        self::assertStringContainsString('// Custom code', file_get_contents($entry));
        self::assertStringContainsString('pages.reader', file_get_contents($entry));
        self::assertStringNotContainsString('pages.delete', file_get_contents($entry));
        self::assertStringNotContainsString('>Create</button>', file_get_contents("$folder/Templates/index.php"));
        self::assertStringNotContainsString('>Update</button>', file_get_contents("$folder/Templates/index.php"));
        file_put_contents($entry, str_replace('pages.reader', 'pages.custom', file_get_contents($entry)));
        $this->expectExceptionMessage('route block in module.php was customized');
        $edit(['get','put']);
    }

    public function test_existing_switch_can_become_a_checkbox_without_a_migration(): void
    {
        $fields = [['name' => 'active', 'type' => 'boolean', 'widget' => 'toggle']];
        $this->generate(['crud' => true, 'table' => 'items', 'parts' => ['database','http','templates'], 'fields' => $fields]);
        $folder = "$this->root/modules/StudioExample";
        $form = "$folder/Templates/index.php";
        $blueprint = "$folder/builder.json";
        // Simulate a previous generator without the switch role and stylesheet.
        $old = preg_replace('/^.*switch\.css.*$/m', '', file_get_contents($form));
        file_put_contents($form, str_replace('role="switch"', '', $old));
        unlink("$folder/assets/css/switch.css");
        $data = json_decode(file_get_contents($blueprint), true);
        $data['generated']['Templates/index.php'] = hash_file('sha256', $form);
        file_put_contents($blueprint, json_encode($data));

        $fields[0]['widget'] = 'checkbox';
        $this->generate(['kind' => 'regenerate', 'fields' => $fields]);
        self::assertCount(1, glob("$folder/Database/Migrations/*.php"));
        self::assertFileExists("$folder/assets/css/switch.css");
        self::assertStringContainsString('role="switch"', file_get_contents($form));
        self::assertStringContainsString("'widget' => 'checkbox'", file_get_contents("$folder/Http/Records.php"));
    }

    public function test_visual_changes_protect_customized_forms_and_stale_blueprints(): void
    {
        $fields = [['name' => 'title','type' => 'string','size' => 80]];
        $this->generate(['crud' => true,'table' => 'tickets','parts' => ['database','http','templates'],'fields' => $fields]);
        $folder = "$this->root/modules/StudioExample";
        $request = ['kind' => 'regenerate','fields' => $fields,'screen' => ['title' => 'Tickets']];
        try {
            $this->generate($request + ['blueprintHash' => 'stale']);
            self::fail('Expected a stale blueprint.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('module changed', $e->getMessage());
        }
        file_put_contents("$folder/Templates/index.php", '<!-- local -->', FILE_APPEND);
        $this->expectExceptionMessage('Templates/index.php was customized');
        $this->generate($request + ['blueprintHash' => hash_file('sha256', "$folder/builder.json")]);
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
