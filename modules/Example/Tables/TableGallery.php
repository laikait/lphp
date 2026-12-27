<?php

declare(strict_types=1);

namespace App\Modules\Example\Tables;

use App\Engine\Database\ConnectionManager;
use App\Engine\Http\HttpException;
use App\Engine\Http\RedirectResponse;
use App\Engine\Http\Request;
use App\Engine\Http\Response;
use App\Engine\Presentation\DataTable;
use App\Engine\Presentation\Form;
use App\Engine\Presentation\FormBuilder;
use App\Engine\Presentation\Pdf;
use App\Engine\Presentation\PdfDocument;
use App\Engine\Presentation\Table;
use App\Engine\Routing\Router;
use App\Engine\Session\Session;
use App\Engine\Template\TemplateManager;

final class TableGallery
{
    private const DEMOS = [
        'basic' => ['Basic table', 'Search products or sort by price.'],
        'columns' => ['Advanced columns', 'Scroll across to see visual cells. Click a code to copy it.'],
        'filters' => ['Search and filters', 'Combine rules, pick a date range or save a filtered view.'],
        'sorting' => ['Sorting and pagination', 'Choose multiple sort keys and adjust the page size.'],
        'editing' => ['Inline editing', 'Create an item or open Edit in a cell. Undo restores your previous change.'],
        'actions' => ['Row and bulk actions', 'Select items to change their status. Open a row menu to duplicate, archive or restore.'],
        'relations' => ['Relationships and trees', 'Expand a parent row to see its children. Open Details for stock locations. A dash means no parent.'],
        'analytics' => ['Grouping and analytics', 'Compare stock by category and status. Subtotals show the displayed rows.'],
        'reports' => ['Export and reporting', 'Choose columns or select rows before downloading a report.'],
        'live' => ['Live updates', 'Stock refreshes every five seconds. Changed rows light up.'],
        'layout' => ['Customization', 'Drag headers or their edges, pin columns and change the density.'],
        'large' => ['Large datasets', 'Scroll through 2,000 items using cursor pages and virtual rendering.'],
    ];

    public function __construct(private readonly Router $router, private readonly DataTable $tables, private readonly FormBuilder $forms, private readonly Session $session) {}

    public function __invoke(Request $request, TemplateManager $templates, string $demo = 'basic'): Response
    {
        $table = $this->build($request, $demo);
        if ($request->isAjax() || $request->query('export') !== null || $request->header('Accept') === 'application/json') {
            return $table->respond();
        }
        $demos = [];
        foreach (self::DEMOS as $key => [$title, $hint]) {
            $demos[$key] = ['title' => $title, 'hint' => $hint, 'url' => $this->router->url('tables.show', ['demo' => $key])];
        }
        $tools = '';
        if ($demo === 'editing' || $demo === 'actions') {
            if ($demo === 'editing') {
                $table->createForm($this->forms->create('add')->action('tables.change', ['demo' => $demo, 'operation' => 'create', 'id' => 0])
                    ->text('name')->required()->length(1, 60)->submit('Add product'));
            }
            if ($this->session->get('gallery.undo') !== null) {
                $tools .= $this->forms->create('undo')->action('tables.change', ['demo' => $demo, 'operation' => 'undo', 'id' => 0])->submit('Undo last change')->render();
            }
        }
        return (new Response($templates->render('@Example/tables', [
            'home' => $this->router->url('home'), 'demos' => $demos, 'active' => $demo,
            'table' => $table->render(), 'tools' => $tools,
        ]), headers: ['Cache-Control' => 'private, no-store']))->withContentType('text/html');
    }

    private function build(Request $request, string $demo): Table
    {
        if (!isset(self::DEMOS[$demo])) {
            throw HttpException::notFound();
        }
        $db = ConnectionManager::fromArray(['examples' => ['dsn' => 'sqlite::memory:']], 'examples')->connection();
        $db->execute('CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT, category TEXT, status TEXT, price INTEGER, stock INTEGER, added TEXT, parent INTEGER, revision INTEGER, position INTEGER, featured INTEGER)');
        $changes = $this->session->get('gallery.rows', []);
        $count = $demo === 'large' ? 2000 : 36 + (int) $this->session->get('gallery.extra', 0);
        $rows = [];
        for ($id = 1; $id <= $count; ++$id) {
            $index = ($id - 1) % 6;
            $rows[] = \array_replace([
                'id' => $id, 'name' => ['Tea', 'Coffee', 'Notebook', 'Pencil', 'Scarf', 'Tote bag'][$index] . ' ' . $id,
                'category' => ['Drinks', 'Stationery', 'Textiles'][\intdiv($index, 2)],
                'status' => $id % 4 ? 'Active' : 'Archived', 'price' => 50 + $id * 17 % 450,
                'stock' => ($id * 13 + ($demo === 'live' && $id % 3 === 1 ? \intdiv(\time(), 5) : 0)) % 100,
                'added' => \date('Y-m-d', \time() - ($id - 1) * 86400),
                'parent' => $index ? $id - $index : null, 'revision' => 1, 'position' => $id, 'featured' => $id % 2,
            ], $changes[$id] ?? []);
        }
        foreach (\array_chunk($rows, 80) as $batch) {
            $db->table('products')->insertMany($batch);
        }
        $target = ['demo' => $demo, 'operation' => 'edit', 'id' => '{id}'];
        $table = $this->tables->query($db->table('products'), $request)->name('demo_' . $demo)->title('Products')
            ->endpoint('tables.show', ['demo' => $demo])->preset('modern')->paginate(10)->column('id');
        if ($demo === 'columns') {
            $table->computed('picture', fn(array $row): string => $request->basePath() . '/assets/core/images/laika.svg')->image(32);
        }
        $table->column('name')->searchable()->sortable();
        if ($demo === 'editing') {
            $table->editable('tables.change', parameters: $target);
        }
        $table->column('category')->sortable()->column('price')->currency('BDT')->sortable();
        if ($demo === 'editing') {
            $table->editable('tables.change', parameters: $target)->inlineForm(fn(array $r): Form => $this->forms->create('price_' . $r['id'])->integer('price')->min(0)->max(1000000)->fill(['price' => $r['price']]));
        }
        $table->column('stock')->sortable()->column('status')->badge($demo === 'columns'
            ? ['Active' => '#000adc', 'Archived' => '#ffffff']
            : ['Active' => 'success', 'Archived' => 'muted']);
        switch ($demo) {
            case 'basic':
                $table->rowNumbers()->states('No matching products. Try another search.', 'Could not load products.');
                break;
            case 'columns':
                $table->column('added')->relativeTime()
                    ->computed('owner', static fn(array $r): string => 'Asha Rahman')->avatar()
                    ->computed('code', static fn(array $r): string => 'SKU-' . $r['id'])->copyable()
                    ->computed('available', static fn(array $r): bool => $r['stock'] > 20)->boolean()
                    ->computed('level', static fn(array $r): int => $r['stock'])->progress(100)
                    ->computed('stars', static fn(array $r): int => 1 + $r['id'] % 5)->rating()
                    ->computed('labels', static fn(array $r): string => $r['category'] . ', Local')->tags()
                    ->computed('shade', static fn(array $r): string => '#126657')->color()
                    ->computed('trend', static fn(array $r): string => '2,8,3,9,12,10,16')->sparkline()
                    ->computed('site', fn(array $r): string => $this->router->url('home'))->link()
                    ->computed('file', fn(array $r): string => $request->basePath() . '/assets/core/images/laika.svg')->file()
                    ->computed('scan', static fn(array $r): string => 'SKU-' . $r['id'])->qrCode();
                break;
            case 'filters':
                $table->column('added')->date('d M Y')->dateRange('added')->filterPreset('Low stock', [['and','stock','lt','20','']])
                    ->multiFilter('category', ['Products' => ['Drinks', 'Stationery', 'Textiles']])->savedViews('demo');
                break;
            case 'sorting':
                $table->multiSort()->pageSizes([5, 10, 25])->paginationPreset('full');
                break;
            case 'editing':
                $table->column('featured')->toggle()->editable('tables.change', parameters: $target)->column('revision')->versioned('revision')->column('position')->reorderable('tables.change', ['demo' => $demo, 'operation' => 'move', 'id' => 0]);
                break;
            case 'actions':
                foreach (['duplicate', 'archive', 'restore'] as $op) {
                    $table->action(
                        \ucfirst($op),
                        'tables.change',
                        allows: static fn(array $r): bool => $op === 'duplicate' || ($op === 'restore') === ($r['status'] === 'Archived'),
                        confirm: \ucfirst($op) . ' this product?',
                        parameters: ['demo' => $demo, 'operation' => $op, 'id' => '{id}'],
                        group: $op === 'duplicate' ? 'Product' : 'Status',
                    );
                }
                $table->rowClass(static fn(array $r): string => $r['status'] === 'Archived' ? 'is-archived' : '')
                    ->actionMenu()->bulkFields($this->forms->create('status')->select('status')->options(['Active' => 'Active','Archived' => 'Archived'])->required())->bulkAction('Update status', 'tables.change', confirm: 'Update selected products?', parameters: ['demo' => $demo, 'operation' => 'bulk', 'id' => 0])
                    ->selectAllMatching()->advancedFilters();
                break;
            case 'relations':
                $table->column('parent', 'Parent ID')->relationship('family', $db->table('products'), 'parent', 'name', label: 'Parent')->tree('parent')->paginate(12)->children(static fn(array $row): array => [
                    ['Location' => 'Dhaka', 'Units' => (int) ($row['stock'] / 2)],
                    ['Location' => 'Sylhet', 'Units' => (int) \ceil($row['stock'] / 2)],
                ]);
                break;
            case 'analytics':
                $table->paginate(36)->groupBy('category')->aggregate('stock')->aggregate('stock', 'avg')->summary()->subtotals()->pivot('category', 'status', 'stock');
                break;
            case 'reports':
                $table->customize()->export(['csv','xlsx','pdf'])->selectableExports()->pdfReport(static fn(iterable $rows): PdfDocument => (new Pdf())->table('Inventory report', $rows)->orientation('landscape')->header('Example inventory'));
                break;
            case 'live':
                $table->autoRefresh(5)->highlightChanges();
                break;
            case 'layout':
                $table->customize('demo')->resizable()->freeze('id')->stickyHeader()->savedViews('demo');
                break;
            case 'large':
                $table->paginate(50)->withoutTotal()->virtualScroll();
                break;
        }
        return $table;
    }

    public function change(Request $request, string $demo, string $operation, string $id): Response
    {
        $rows = $this->session->get('gallery.rows', []);
        $extra = (int) $this->session->get('gallery.extra', 0);
        $snapshot = [$rows, $extra];
        $key = (int) $id;
        $name = $request->input('name');
        if (!\in_array($demo, ['editing', 'actions'], true) || !\ctype_digit($id) || $key > 36 + $extra) {
            throw HttpException::notFound();
        }
        $allowed = $demo === 'editing' ? ['edit','create','move','undo'] : ['archive','restore','duplicate','bulk','undo'];
        if (!\in_array($operation, $allowed, true)) {
            throw HttpException::notFound();
        }
        if ($operation === 'undo' && ($last = $this->session->pull('gallery.undo'))) {
            [$rows, $extra] = $last;
        } elseif ($operation === 'bulk' && $demo === 'actions') {
            $status = $request->input('status');
            if (!\in_array($status, ['Active','Archived'], true)) {
                throw HttpException::badRequest('Choose a status.');
            }
            foreach ($this->build($request, $demo)->selected('Update status') as $row) {
                $rows[$row['id']]['status'] = $status;
            }
        } elseif ($operation === 'move' && $demo === 'editing') {
            $ids = $request->input('order');
            if (!\is_array($ids) || \count($ids) < 2 || \count($ids) > 10) {
                throw HttpException::badRequest('Choose rows to reorder.');
            }
            $positions = [];
            foreach ($ids as $item) {
                if (!\is_string($item) || !\ctype_digit($item) || (int) $item < 1 || (int) $item > 36 + $extra) {
                    throw HttpException::badRequest('Invalid product.');
                }
                $positions[] = $rows[(int) $item]['position'] ?? (int) $item;
            }
            if (\count(\array_unique($positions)) !== \count($ids)) {
                throw HttpException::badRequest('Duplicate product.');
            }
            \sort($positions);
            foreach (\array_values($ids) as $i => $item) {
                $rows[(int) $item]['position'] = $positions[$i];
            }
        } elseif ($operation === 'create' || ($operation === 'duplicate' && $key)) {
            if ($extra >= 50) {
                throw HttpException::badRequest('Sample product limit reached.');
            }
            $new = 36 + ++$extra;
            if ($operation === 'duplicate') {
                $source = $this->build($request, $demo)->matching()->where('id', $key)->first() ?? throw HttpException::notFound();
                $rows[$new] = ['name' => \mb_substr($source['name'], 0, 52) . ' copy', 'category' => $source['category'], 'price' => $source['price'], 'stock' => $source['stock'], 'status' => $source['status']];
            } elseif (\is_string($name) && \trim($name) !== '' && \mb_strlen($name) <= 60) {
                $rows[$new] = ['name' => $name, 'status' => 'Active'];
            } else {
                throw HttpException::badRequest('Enter a product name.');
            }
        } elseif ($key && $operation === 'edit') {
            $revision = $rows[$key]['revision'] ?? 1;
            Table::checkVersion($request, $revision);
            $price = \filter_var($request->input('price'), FILTER_VALIDATE_INT);
            if (\is_string($name) && \trim($name) !== '' && \mb_strlen($name) <= 60) {
                $rows[$key]['name'] = $name;
            } elseif (\in_array($request->input('featured'), ['0','1'], true)) {
                $rows[$key]['featured'] = (int) $request->input('featured');
            } elseif ($price !== false && $price >= 0 && $price <= 1000000) {
                $rows[$key]['price'] = $price;
            } else {
                throw HttpException::badRequest('Invalid product details.');
            }
            $rows[$key]['revision'] = $revision + 1;
        } elseif ($key && \in_array($operation, ['archive', 'restore'], true)) {
            $rows[$key]['status'] = $operation === 'archive' ? 'Archived' : 'Active';
        } else {
            throw HttpException::badRequest('Unknown product action.');
        }
        if ($operation !== 'undo') {
            $this->session->set('gallery.undo', $snapshot);
        }
        $this->session->set('gallery.rows', $rows);
        $this->session->set('gallery.extra', $extra);
        return new RedirectResponse($this->router->url('tables.show', ['demo' => $demo, 'page' => isset($new) ? (int) \ceil($new / 10) : 1]), 303);
    }
}
