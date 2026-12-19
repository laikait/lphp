<?php

declare(strict_types=1);

namespace App\Tests\Feature;

use App\Engine\Cache\Cache;
use App\Engine\Cache\Stores\ArrayStore;
use App\Engine\Container\Container;
use App\Engine\Database\Connection;
use App\Engine\Database\ConnectionManager;
use App\Engine\Http\HttpException;
use App\Engine\Http\Request;
use App\Engine\Presentation\DataTable;
use App\Engine\Presentation\Table;
use App\Engine\Presentation\TableBulkTask;
use App\Engine\Presentation\TableViews;
use App\Engine\Presentation\TableWork;
use App\Engine\Storage\Storage;
use App\Modules\Example\Jobs\RunTable;
use App\Tests\Support\TestCase;

final class TableGalleryTest extends TestCase
{
    public function test_gallery(): void
    {
        $app = $this->shippedApplication(['app' => ['debug' => true]])->boot();
        foreach (['', '/columns','/filters','/sorting','/editing','/actions','/relations','/analytics','/reports','/live','/layout','/large'] as $path) {
            $response = $app->handle(Request::create('GET', '/tables' . $path, ['headers' => ['Accept' => 'text/html']]));
            self::assertSame(200, $response->status(), $path);
            self::assertStringContainsString('data-grid=', $response->body());
        }
    }
    private function products(): Connection
    {
        $db = ConnectionManager::fromArray(['sample' => ['dsn' => 'sqlite::memory:']], 'sample')->connection();
        $db->execute('CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT, price INTEGER, owner INTEGER)');
        $db->execute("INSERT INTO products VALUES (1,'Tea',10,1),(2,'Coffee',15,1),(3,'Tea',20,1),(4,'Coffee',5,2)");
        return $db;
    }

    public function test_badges_mix_hex_backgrounds_with_named_tones(): void
    {
        $table = (new DataTable(Request::create('GET', '/products')))->query($this->products()->table('products'))
            ->column('id')->column('name')->badge(['Tea' => '#ffffff', 'Coffee' => '#000adc'])
            ->column('price')->badge(['10' => 'success', '15' => '#AbC', '20' => '#fff;color:red']);
        $html = $table->render();
        self::assertStringContainsString('style="background-color:#ffffff;color:#000"', $html);
        self::assertStringContainsString('style="background-color:#000adc;color:#fff"', $html);
        self::assertStringContainsString('style="background-color:#AbC;color:#000"', $html);
        self::assertStringContainsString('data-tone="success"', $html);
        self::assertStringNotContainsString('background-color:#fff;color:red', $html);
        self::assertSame(['1', 'Tea', '10'], \iterator_to_array($table->exportRows())[1]);
    }

    public function test_filters_sorting_selection_and_exports_retain_scope(): void
    {
        $request = Request::create('POST', '/products', ['body' => ['all_matching' => '1'],'query' => [
            'rules' => '[["and","price","between","8","12"],["or","name","equals","Coffee",""]]',
            'order' => '[["price","desc"],["name","asc"]]',
            'ids' => ['2','4'],'columns' => ['price','name'],
        ]]);
        $table = (new DataTable($request))->query($this->products()->table('products')->where('owner', 1))
            ->column('id')->column('name')->sortable()->column('price')->sortable()
            ->advancedFilters()->multiSort()->aggregate('price')->aggregate('price', 'avg')
            ->bulkAction('Change', '/change')->selectAllMatching()->selectableExports();
        $data = $table->data();
        self::assertSame([2,1], \array_column($data['rows'], 'id'));
        self::assertSame(12.5, $data['metrics']['price']['avg'] ?? null);
        self::assertSame([1,2], \array_column($table->selected('Change'), 'id'));
        self::assertSame([['Price','Name'],['15','Coffee']], \iterator_to_array($table->exportRows()));
    }

    public function test_cursor_filter_plugins_and_cache(): void
    {
        $db = $this->products();
        $request = Request::create('GET', '/list', ['query' => ['after' => '1','custom' => '{"minimum":"10"}','facets' => '{"name":["Tea","Coffee"]}']]);
        $table = (new DataTable($request))->query($db->table('products'))->column('id')->column('name')->column('price')
            ->filterPlugin('minimum', static fn($q, $v) => $q->where('price', '>=', $v))
            ->multiFilter('name', ['Drinks' => ['Tea','Coffee']])->cursorPagination()->paginate(1)->cache(new Cache(new ArrayStore()), 'actor.1');
        self::assertSame('2', $table->data()['nextCursor'] ?? null);
        $db->table('products')->where('id', 2)->update(['price' => 0]);
        self::assertSame(15, $table->data()['rows'][0]['price']);
        self::assertStringContainsString('after=2', $table->render());
    }

    public function test_all_matching_rechecks_permissions(): void
    {
        $table = (new DataTable(Request::create('POST', '/change', ['body' => ['all_matching' => '1']])))->query($this->products()->table('products'))
            ->column('id')->bulkAction('Change', '/change', static fn(array $r): bool => $r['id'] !== 3)->selectAllMatching();
        $this->expectException(HttpException::class);
        $table->selected('Change');
    }

    public function test_invalid_rule_fields_are_rejected(): void
    {
        $request = Request::create('GET', '/products', ['query' => ['rules' => '[["and","owner","equals","1",""]]']]);
        $this->expectException(HttpException::class);
        (new DataTable($request))->query($this->products()->table('products'))->column('id')->advancedFilters()->data();
    }

    public function test_stale_edits_conflict(): void
    {
        try {
            Table::checkVersion(Request::create('POST', '/edit', ['body' => ['_version' => '7']]), 8);
            self::fail('A stale change was accepted.');
        } catch (HttpException $e) {
            self::assertSame(409, $e->status());
        }
    }

    public function test_views_are_scoped_and_can_be_replaced(): void
    {
        $db = $this->products();
        TableViews::install($db->tables());
        $views = new TableViews($db);
        $read = Request::create('POST', '/views', ['body' => ['table' => 'products']]);
        $save = Request::create('POST', '/views', ['body' => ['table' => 'products','views' => '[{"name":"Tea","query":"?search=Tea","layout":{"columns":[]}}]']]);
        $views->respond($save, 'workspace', '1', 'products');
        self::assertSame('Tea', $views->respond($read, 'workspace', '1', 'products')->data()[0]['name']);
        self::assertSame([], $views->respond($read, 'other', '1', 'products')->data());
        self::assertSame([], $views->respond($read, 'workspace', '2', 'products')->data());
        $views->respond(Request::create('POST', '/views', ['body' => ['table' => 'products','views' => '[]']]), 'workspace', '1', 'products');
        self::assertSame([], $views->respond($read, 'workspace', '1', 'products')->data());
    }

    public function test_worker_progress_and_scoped_report(): void
    {
        $container = new Container();
        $cache = new Cache(new ArrayStore());
        $storage = Storage::fake();
        $container->instance(Storage::class, $storage);
        $db = $this->products();
        $container->instance(Connection::class, $db);
        $report = new TableWork(SampleProductsTask::class, ['owner' => 1]);
        (new RunTable($report))->handle($container, $cache);
        $result = TableWork::progress($cache, $report->id);
        self::assertSame('complete', $result['state']);
        self::assertSame("Id,Name\n1,Tea\n2,Coffee\n3,Tea\n", $storage->disk()->get($result['path']));
        for ($id = 5;$id <= 108;++$id) {
            $db->table('products')->insert(['id' => $id,'name' => 'Tea','price' => 1,'owner' => 1]);
        }
        $change = new TableWork(SampleProductsTask::class, ['owner' => 1], action: 'archive');
        (new RunTable($change))->handle($container, $cache);
        self::assertSame(107, TableWork::progress($cache, $change->id)['done']);
        self::assertSame(107, $db->table('products')->where('price', 0)->count());
    }
}

final class SampleProductsTask implements TableBulkTask
{
    public function __construct(private readonly Connection $db) {}

    public function table(array $context): Table
    {
        return (new DataTable())->query($this->db->table('products')->where('owner', $context['owner']))->column('id')->column('name')->bulkAction('archive', '/archive');
    }

    public function apply(string $action, array $rows, array $context): void
    {
        $this->db->table('products')->where('owner', $context['owner'])->whereIn('id', \array_column($rows, 'id'))->update(['price' => 0]);
    }
}
