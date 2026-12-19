<?php

declare(strict_types=1);

namespace App\Tests\Feature;

use App\Engine\Cache\Cache;
use App\Engine\Cache\Stores\ArrayStore;
use App\Engine\Database\Connection;
use App\Engine\Database\ConnectionManager;
use App\Engine\Http\HttpException;
use App\Engine\Http\Request;
use App\Engine\Presentation\DataTable;
use App\Engine\Presentation\PaginationDiagnostics;
use App\Engine\Presentation\Table;
use App\Tests\Support\TestCase;

final class TablePaginationTest extends TestCase
{
    private Connection $db;

    /** @var list<string> */
    private array $sql = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = ConnectionManager::fromArray(['sample' => ['dsn' => 'sqlite::memory:']], 'sample')->connection();
        $this->db->execute('CREATE TABLE products (id INTEGER PRIMARY KEY, price INTEGER, owner INTEGER)');
        $this->db->execute('INSERT INTO products VALUES (1,10,1),(2,10,1),(3,10,1),(4,20,1),(5,30,1),(6,30,2)');
        $this->db->observe(function (string $sql): void {
            $this->sql[] = $sql;
        });
    }

    /** @param array<string,mixed> $query */
    private function inventory(array $query = [], int $owner = 1): Table
    {
        return (new DataTable(Request::create('GET', '/products', ['query' => $query])))
            ->query($this->db->table('products')->where('owner', $owner))
            ->column('id')->column('price')->sortable()->paginate(2);
    }

    public function test_bidirectional_composite_cursors_use_one_scoped_query_per_page(): void
    {
        foreach (['asc','desc'] as $direction) {
            $fetch = fn(array $query) => $this->inventory($query)->cursorPagination('price', $direction)->withoutTotal()->data();
            $one = $fetch([]);
            self::assertArrayHasKey('nextCursor', $one);
            $two = $fetch(['after' => $one['nextCursor'] ?? null]);
            self::assertArrayHasKey('nextCursor', $two);
            $three = $fetch(['after' => $two['nextCursor'] ?? null]);
            self::assertArrayHasKey('previousCursor', $three);
            $back = $fetch(['before' => $three['previousCursor'] ?? null]);
            self::assertSame($two['rows'], $back['rows']);
            self::assertArrayHasKey('previousCursor', $back);
            self::assertSame($one['rows'], $fetch(['before' => $back['previousCursor'] ?? null])['rows']);
            self::assertSame($direction === 'asc' ? [1,2,3,4,5] : [5,4,3,2,1], \array_column([...$one['rows'],...$two['rows'],...$three['rows']], 'id'));
            self::assertNull($two['total']);
            self::assertArrayNotHasKey('previousCursor', $one);
            self::assertArrayNotHasKey('nextCursor', $three);
        }
        self::assertCount(10, $this->sql);
        self::assertDoesNotMatchRegularExpression('/COUNT\(|OFFSET/i', \implode(' ', $this->sql));
    }

    public function test_sql_server_cursor_compiles_with_a_zero_offset_and_key_tie_breaker(): void
    {
        $source = ConnectionManager::fromArray(['test' => ['dsn' => 'sqlsrv:never-opened']], 'test')->connection();
        $cursor = $this->inventory()->cursorPagination('price', 'desc')->data()['nextCursor'] ?? throw new \LogicException('Expected a cursor.');
        $request = Request::create('GET', '/products', ['query' => ['after' => $cursor,'page' => '50000']]);
        $compiled = (new DataTable($request))->query($source->table('products'))->column('id')->column('price')
            ->cursorPagination('price', 'desc')->withoutTotal()->paginate(2)->pageQuery()->compile();
        self::assertStringContainsString('ORDER BY [price] DESC, [id] DESC OFFSET 0 ROWS FETCH NEXT 3 ROWS ONLY', $compiled['sql']);
        self::assertSame(['20','20','20','4'], $compiled['bindings']);
    }

    public function test_cursor_links_reset_direction_and_filters_drop_boundaries(): void
    {
        $html = $this->inventory(['before' => '5','page' => '2'])->cursorPagination()->withoutTotal()->render();
        self::assertStringContainsString('before=3', $html);
        self::assertStringContainsString('after=4', $html);
        self::assertStringNotContainsString('name="before"', $html);
        self::assertStringNotContainsString('Total ', $html);
        $this->expectException(HttpException::class);
        $this->inventory(['after' => '1','before' => '3'])->cursorPagination()->data();
    }

    public function test_malformed_composite_cursor_is_rejected(): void
    {
        $this->expectException(HttpException::class);
        $this->inventory(['after' => 'invalid'])->cursorPagination('price')->data();
    }

    public function test_simple_and_estimated_use_a_probe_instead_of_counting(): void
    {
        $first = $this->inventory()->simplePagination()->data();
        self::assertNull($first['total']);
        self::assertTrue($first['hasMore'] ?? null);
        $middle = $this->inventory(['page' => '2'])->estimatedTotal(1)->render();
        self::assertStringContainsString('≈ 1', $middle);
        self::assertStringContainsString('page=3', $middle);
        $last = $this->inventory(['page' => '3'])->estimatedTotal(static fn() => 9000)->data();
        self::assertFalse($last['hasMore'] ?? null);
        self::assertTrue($last['estimated'] ?? null);
        self::assertCount(3, $this->sql);
        self::assertStringNotContainsString('COUNT', \implode(' ', $this->sql));
    }

    public function test_cached_counts_span_pages_and_isolate_query_scopes(): void
    {
        $cache = new Cache(new ArrayStore());
        self::assertSame(5, $this->inventory()->cacheTotal($cache, 'inventory')->data()['total']);
        self::assertSame(5, $this->inventory(['page' => '2','sort' => 'price'])->cacheTotal($cache, 'inventory')->data()['total']);
        self::assertSame(1, $this->inventory([], 2)->cacheTotal($cache, 'inventory')->data()['total']);
        self::assertSame(2, \substr_count(\implode(' ', $this->sql), 'COUNT(*)'));
        self::assertCount(5, $this->sql);
    }

    public function test_full_pagination_preserves_criteria_and_compact_hides_numbers(): void
    {
        $html = $this->inventory(['page' => '2','sort' => 'price','direction' => 'desc'])->paginationPreset('full')->render();
        foreach (['data-page-jump','name="page" type="number" min="1" max="3"','name="direction" value="desc"','First','Last'] as $text) {
            self::assertStringContainsString($text, $html);
        }
        self::assertStringNotContainsString('aria-current="page"', $this->inventory()->paginationPreset('compact')->render());
        self::assertStringContainsString('data-page-jump', $this->inventory()->jumpToPage()->render());
    }

    public function test_diagnostics_identify_slow_counts_offsets_and_missing_index(): void
    {
        $stats = new PaginationDiagnostics($this->db, 0);
        $this->inventory(['page' => '6001','sort' => 'price'])->diagnosePagination($stats)->data();
        self::assertSame(['slow_page','deep_offset','check_order_index'], $stats->entries()[0]['warnings']);
        self::assertSame(['slow_count'], $stats->entries()[1]['warnings']);
        $this->db->execute('CREATE INDEX product_sort ON products (owner,price,id)');
        $this->inventory()->cursorPagination('price')->withoutTotal()->diagnosePagination($stats)->data();
        self::assertSame(['slow_page'], $stats->entries()[2]['warnings']);
        self::assertCount(3, $stats->entries());
    }
}
