<?php

declare(strict_types=1);

use App\Engine\Database\ConnectionManager;
use App\Engine\Http\Request;
use App\Engine\Presentation\DataTable;
use App\Engine\Presentation\PaginationDiagnostics;
use App\Engine\Presentation\Table;

require __DIR__ . '/../vendor/autoload.php';

// Isolated from application configuration and data.
$db = ConnectionManager::fromArray(['bench' => ['dsn' => 'sqlite::memory:']], 'bench')->connection();
$db->execute('CREATE TABLE inventory (id INTEGER PRIMARY KEY, price INTEGER NOT NULL)');
$db->execute('CREATE TABLE digits (n INTEGER PRIMARY KEY)');
$db->execute('INSERT INTO digits VALUES (0),(1),(2),(3),(4),(5),(6),(7),(8),(9)');
$db->execute('INSERT INTO inventory (id, price)
    SELECT num + 1, num - (num % 10) FROM (
        SELECT a.n + 10*b.n + 100*c.n + 1000*d.n + 10000*e.n + 100000*f.n AS num
        FROM digits a CROSS JOIN digits b CROSS JOIN digits c CROSS JOIN digits d CROSS JOIN digits e CROSS JOIN digits f
    ) data_rows ORDER BY num');
$db->execute('CREATE INDEX inventory_price_id ON inventory (price, id)');
if ($db->table('inventory')->count() !== 1000000) {
    throw new RuntimeException('Unexpected dataset size.');
}
$make = static fn(string $query): Table => (new DataTable(Request::create('GET', '/inventory?' . $query)))
    ->query($db->table('inventory'))->column('id')->column('price')->paginate(25);

$tests = [
    'Numbered' => $make('page=36001'),
    'Simple' => $make('page=36001')->simplePagination(),
    'Cursor' => $make('after=900000')->cursorPagination()->withoutTotal(),
];
$queries = 0;
$db->observe(static function () use (&$queries): void {
    ++$queries;
});
foreach ($tests as $name => $table) {
    $times = [];
    for ($i = 0; $i < 8; ++$i) {
        $queries = 0;
        $start = hrtime(true);
        $data = $table->data();
        $elapsed = (hrtime(true) - $start) / 1e6;
        if (array_map('intval', array_column($data['rows'], 'id')) !== range(900001, 900025)) {
            throw new RuntimeException('Wrong page.');
        }
        if ($i > 0) {
            $times[] = $elapsed;
        }
    }
    sort($times);
    printf("%s %-10s median %.3f ms, %d statements\n", $db->driver(), $name, $times[3], $queries);
}

// Check a descending page boundary inside a group of ten equal prices.
$diagnostics = new PaginationDiagnostics($db);
$first = $make('')->cursorPagination('price', 'desc')->withoutTotal()->diagnosePagination($diagnostics)->data();
$next = $make('after=' . ($first['nextCursor'] ?? throw new RuntimeException('Expected a cursor.')))->cursorPagination('price', 'desc')->withoutTotal()->data();
$back = $make('before=' . ($next['previousCursor'] ?? throw new RuntimeException('Expected a cursor.')))->cursorPagination('price', 'desc')->withoutTotal()->data();
if ($first['rows'] !== $back['rows'] || (int) $next['rows'][0]['id'] !== 999975 || $diagnostics->entries()[0]['warnings']) {
    throw new RuntimeException('Cursor round trip or index check failed. ' . json_encode($diagnostics->entries()));
}
echo "Composite cursor and index check passed.\n";
