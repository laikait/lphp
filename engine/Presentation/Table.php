<?php

declare(strict_types=1);

namespace App\Engine\Presentation;

use App\Engine\Database\Query\QueryBuilder;
use App\Engine\Http\HttpException;
use App\Engine\Http\JsonResponse;
use App\Engine\Http\Request;
use App\Engine\Http\Response;
use App\Engine\Http\StreamResponse;
use App\Engine\Routing\Router;
use App\Engine\Security\Csrf;
use App\Engine\Template\TemplateManager;

final class Table extends Component
{
    /** @var array<string,TableColumn> */
    private array $columns = [];
    /** @var array<string,array<int|string,string>> */
    private array $filters = [];
    /** @var list<TableAction> */
    private array $actions = [];
    /** @var array<string,TableAction> */
    private array $bulk = [];
    /** @var list<string> */
    private array $exports = [];
    /** @var array<string,string> */
    private array $ranges = [];
    /** @var list<int> */
    private array $sizes = [];
    /** @var array<string,string> */
    private array $totals = [];
    /** @var (\Closure(array<string,mixed>):string)|null */
    private ?\Closure $detail = null;
    private ?string $group = null;
    private bool $columnSearch = false;
    private bool $customize = false;
    private bool $sticky = false;
    private bool $print = false;
    private ?string $preferences = null;
    private int $refresh = 0;
    private int $selectionLimit = 0;
    private int $size = 25;
    private string $name = 'records';
    private string $title = 'Records';
    private ?string $endpoint = null;
    private ?TableColumn $current = null;

    public function __construct(private readonly QueryBuilder $source, ?Request $request, ?Csrf $csrf, ?TemplateManager $templates, ?Router $router = null)
    {
        parent::__construct($request, $csrf, $templates, $router);
    }

    public function name(string $name): self
    {
        $this->name = self::identifier($name);

        return $this;
    }

    public function title(string $title): self
    {
        $this->title = $title;

        return $this;
    }

    /** @param array<string,string|int|float> $parameters */
    public function endpoint(string $path, array $parameters = []): self
    {
        $this->endpoint = $this->destination($path, $parameters);

        return $this;
    }

    public function column(string $name, ?string $label = null): self
    {
        self::identifier($name);
        if (isset($this->columns[$name])) {
            throw new \InvalidArgumentException('Duplicate table column.');
        }
        $this->columns[$name] = $this->current = new TableColumn($name, $label ?? \ucfirst(\str_replace('_', ' ', $name)));

        return $this;
    }

    /** @param \Closure(array<string,mixed>):mixed $compute */
    public function computed(string $name, \Closure $compute, ?string $label = null): self
    {
        $this->column($name, $label)->last()->compute = $compute;
        return $this;
    }

    /** Load related labels in one scoped query per batch. */
    public function relationship(string $name, QueryBuilder $query, string $foreignKey, string $value, string $key = 'id', ?string $label = null): self
    {
        $this->databaseColumn($foreignKey);
        self::identifier($value);
        self::identifier($key);
        $column = $this->column($name, $label)->last();
        $column->relation = new TableRelation($query, $foreignKey, $key, $value);
        return $this;
    }

    /** @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    private function enrich(array $rows): array
    {
        foreach ($this->columns as $column) {
            if ($column->relation !== null) {
                $rows = $column->relation->load($column->name, $rows);
            }
            if ($column->compute !== null) {
                foreach ($rows as $i => $row) {
                    $rows[$i][$column->name] = ($column->compute)($row);
                }
            }
        }
        return $rows;
    }

    private function databaseColumn(string $name): TableColumn
    {
        $column = $this->columns[$name] ?? null;
        if (!$column || $column->compute || $column->relation) {
            throw new \LogicException('Declare a database column first.');
        }
        return $column;
    }

    public function dateRange(string $column): self
    {
        $this->ranges[self::identifier($column)] = 'date';
        return $this;
    }

    public function numberRange(string $column): self
    {
        $this->ranges[self::identifier($column)] = 'number';
        return $this;
    }

    public function columnSearch(): self
    {
        $this->columnSearch = true;
        return $this;
    }

    /** @param non-empty-list<int> $sizes */
    public function pageSizes(array $sizes): self
    {
        foreach ($sizes as $size) {
            if (!\is_int($size) || $size < 1 || $size > 100) {
                throw new \InvalidArgumentException('Invalid page size.');
            }
        }
        $this->sizes = $sizes;
        return $this;
    }

    public function aggregate(string $column, string $operation = 'sum'): self
    {
        $this->databaseColumn($column);
        if (!\in_array($operation, ['sum','avg','min','max','count'], true)) {
            throw new \InvalidArgumentException('Unknown aggregate.');
        }
        $this->totals[$column] = $operation;
        return $this;
    }

    public function groupBy(string $column): self
    {
        $this->group = $this->databaseColumn($column)->name;
        return $this;
    }

    /** @param \Closure(array<string,mixed>):string $display */
    public function details(\Closure $display): self
    {
        $this->detail = $display;
        return $this;
    }

    /** @param \Closure(array<string,mixed>):bool|null $allows
     *  @param array<string,string|int|float> $parameters
     */
    public function editable(string $url, ?\Closure $allows = null, array $parameters = []): self
    {
        $target = $this->target($url, $parameters);
        $method = $target instanceof NamedTarget ? $target->method() : 'POST';
        if (!\in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
            throw new \InvalidArgumentException('Inline edits require POST, PUT or PATCH.');
        }
        $this->databaseColumn($this->last()->name)->editor = new TableAction('Save', $target, $method, $allows, null);
        return $this;
    }

    public function customize(?string $preferenceKey = null): self
    {
        $this->customize = true;
        $this->preferences = $preferenceKey;
        return $this;
    }

    public function stickyHeader(): self
    {
        $this->sticky = true;
        return $this;
    }

    public function printable(): self
    {
        $this->print = true;
        return $this;
    }

    public function autoRefresh(int $seconds = 60): self
    {
        if ($seconds < 1 || $seconds > 86400) {
            throw new \InvalidArgumentException('Use a refresh interval between 1 and 86400 seconds.');
        }
        $this->refresh = $seconds;
        return $this->ajax();
    }

    public function crossPageSelection(int $limit = 500): self
    {
        if ($limit < 1 || $limit > 900) {
            throw new \InvalidArgumentException('Use a selection limit between 1 and 900.');
        }
        $this->selectionLimit = $limit;
        return $this->ajax();
    }

    private function last(): TableColumn
    {
        return $this->current ?? throw new \LogicException('Add a column first.');
    }

    public function sortable(): self
    {
        $this->databaseColumn($this->last()->name)->sortable = true;

        return $this;
    }

    public function searchable(): self
    {
        $this->databaseColumn($this->last()->name)->searchable = true;

        return $this;
    }

    public function badge(): self
    {
        $this->last()->badge = true;

        return $this;
    }

    public function css(string $classes): self
    {
        $this->last()->class = $classes;

        return $this;
    }

    /** @param \Closure(mixed, array<string,mixed>):string $formatter */
    public function format(\Closure $formatter): self
    {
        $this->last()->formatter = $formatter;

        return $this;
    }

    public function currency(string $currency, int $decimals = 2): self
    {
        if ($decimals < 0 || $decimals > 8) {
            throw new \InvalidArgumentException('Invalid currency precision.');
        }

        return $this->format(static fn(mixed $value): string => \is_numeric($value) ? $currency . ' ' . \number_format((float) $value, $decimals) : '');
    }

    /** @param array<int|string,string> $options */
    public function filter(string $column, array $options): self
    {
        $this->filters[self::identifier($column)] = $options;

        return $this;
    }

    /** @param \Closure(array<string,mixed>):bool|null $allows
     *  @param array<string,string|int|float> $parameters
     */
    public function action(string $label, string $url, ?string $method = null, ?\Closure $allows = null, ?string $icon = null, ?string $confirm = null, array $parameters = []): self
    {
        $target = $this->target($url, $parameters);
        $method = \strtoupper($method ?? ($target instanceof NamedTarget ? $target->method() : 'GET'));
        if ($target instanceof NamedTarget && $method !== $target->method()) {
            throw new \InvalidArgumentException('The action method must match the named route.');
        }
        if (!\in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            throw new \InvalidArgumentException('Unsupported row action method.');
        }
        $this->actions[] = new TableAction($label, $target, $method, $allows, $icon, $confirm);

        return $this;
    }

    /** @param \Closure(array<string,mixed>):bool|null $allows
     *  @param array<string,string|int|float> $parameters
     */
    public function bulkAction(string $label, string $url, ?\Closure $allows = null, ?string $icon = null, ?string $confirm = null, array $parameters = []): self
    {
        if (isset($this->bulk[$label])) {
            throw new \InvalidArgumentException('Bulk actions need distinct labels.');
        }
        $target = $this->target($url, $parameters);
        if ($target instanceof NamedTarget && $target->method() !== 'POST') {
            throw new \InvalidArgumentException('Bulk actions require POST.');
        }
        $path = $target instanceof NamedTarget ? self::local($target->url()) : $target;
        $this->bulk[$label] = new TableAction($label, $path, 'POST', $allows, $icon, $confirm);

        return $this;
    }

    /** Re-read all selected IDs inside the original query scope before making changes.
     * @return list<array<string,mixed>>
     */
    public function selected(string $action): array
    {
        $rule = $this->bulk[$action] ?? throw new \InvalidArgumentException('Unknown bulk action.');
        $ids = $this->request?->input('ids');
        if (!$this->request?->isMethod('POST') || !\is_array($ids) || !\array_is_list($ids) || !$ids || \count($ids) > ($this->selectionLimit ?: \max([$this->size, ...$this->sizes]))) {
            throw HttpException::badRequest('Invalid selection count.');
        }
        $wanted = [];
        foreach ($ids as $id) {
            if ((!\is_string($id) && !\is_int($id)) || $id === '') {
                throw HttpException::badRequest('Invalid selection.');
            }
            $wanted[(string) $id] = true;
        }
        $columns = $this->names();
        $key = $columns[0];
        $rows = $this->enrich($this->source->select(...$columns)->whereIn($key, \array_keys($wanted))->get());
        foreach ($rows as $row) {
            $id = $row[$key] ?? null;
            if (!\is_scalar($id) || !isset($wanted[(string) $id]) || !$rule->allowed($row)) {
                throw HttpException::forbidden();
            }
            unset($wanted[(string) $id]);
        }
        if ($wanted) {
            throw HttpException::forbidden();
        }

        return $rows;
    }

    public function paginate(int $size): self
    {
        if ($size < 1 || $size > 100) {
            throw new \InvalidArgumentException('Use a page size between 1 and 100.');
        }
        $this->size = $size;

        return $this;
    }

    /** @param list<string> $formats */
    public function export(array $formats): self
    {
        if (\array_diff($formats, ['csv', 'pdf', 'xlsx'])) {
            throw new \InvalidArgumentException('Supported exports are csv, xlsx and pdf.');
        }
        $this->exports = $formats;

        return $this;
    }

    /** @return non-empty-list<string> */
    private function names(): array
    {
        if (!$this->columns) {
            throw new \LogicException('Add at least one table column.');
        }

        $names = \array_keys(\array_filter($this->columns, static fn(TableColumn $column): bool => !$column->compute && !$column->relation));
        if (!$names || $names[0] !== \array_key_first($this->columns)) {
            throw new \LogicException('The first column must be a database key.');
        }
        return $names;
    }

    private function parameter(string $key, string $default = ''): string
    {
        $value = $this->request?->query($key) ?? $default;
        if (!\is_string($value) && !\is_int($value)) {
            throw HttpException::badRequest('Invalid table parameter.');
        }

        return (string) $value;
    }

    /** @return array{search:string,filter:array<string,string>,sort:string,direction:string,page:int,size:int,from:array<string,string>,to:array<string,string>,column:array<string,string>} */
    private function parameters(): array
    {
        $this->names();
        $search = $this->parameter('search');
        $sort = $this->parameter('sort');
        $direction = $this->parameter('direction', 'asc');
        $page = $this->parameter('page', '1');
        if (!\preg_match('/^[1-9][0-9]{0,6}$/D', $page) || ($sort !== '' && !($this->columns[$sort]->sortable ?? false)) || !\in_array($direction, ['asc', 'desc'], true)) {
            throw HttpException::badRequest('Invalid page or sort.');
        }
        $values = $this->request?->query('filter') ?? [];
        if (!\is_array($values)) {
            throw HttpException::badRequest('Invalid filters.');
        }
        $filter = [];
        foreach ($values as $name => $value) {
            if ($value === '') {
                continue;
            }
            if (!\is_string($name) || (!\is_string($value) && !\is_int($value)) || !isset($this->filters[$name][$value])) {
                throw HttpException::badRequest('Invalid filter.');
            }
            $filter[$name] = (string) $value;
        }

        $size = $this->parameter('size', (string) $this->size);
        if ((string) (int) $size !== $size || !\in_array((int) $size, [$this->size, ...$this->sizes], true)) {
            throw HttpException::badRequest('Invalid page size.');
        }
        return ['size' => (int) $size, 'from' => $this->criteria('from'), 'to' => $this->criteria('to'), 'column' => $this->criteria('column'), 'search' => $search, 'sort' => $sort, 'direction' => $direction, 'filter' => $filter, 'page' => (int) $page];
    }

    /** @return array<string,string> */
    private function criteria(string $key): array
    {
        $input = $this->request?->query($key) ?? [];
        if (!\is_array($input)) {
            throw HttpException::badRequest('Invalid criteria.');
        }
        $values = [];
        foreach ($input as $column => $value) {
            if ($value === '') {
                continue;
            }
            if (!\is_string($column) || !\is_string($value)) {
                throw HttpException::badRequest('Invalid criterion.');
            }
            $valid = $key === 'column'
                ? $this->columnSearch && \in_array($column, $this->searchColumns(), true)
                : match ($this->ranges[$column] ?? '') {
                    'date' => \preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D', $value, $m) && \checkdate((int) $m[2], (int) $m[3], (int) $m[1]),
                    'number' => \is_numeric($value) && \is_finite((float) $value),
                    default => false,
                };
            if (!$valid) {
                throw HttpException::badRequest('Invalid criterion.');
            }
            $values[$column] = $value;
        }
        return $values;
    }

    /** @return list<string> */
    private function searchColumns(): array
    {
        return \array_keys(\array_filter($this->columns, static fn(TableColumn $column): bool => $column->searchable));
    }

    private function filtered(): QueryBuilder
    {
        $params = $this->parameters();

        $query = DataTable::filtered($this->source, $this->searchColumns(), $params['search'], $params['filter']);
        foreach ($params['column'] as $name => $term) {
            $query = $query->where($name, 'like', '%' . $term . '%');
        }
        foreach ($params['from'] as $name => $value) {
            $query = $query->where($name, '>=', $value);
        }
        foreach ($params['to'] as $name => $value) {
            if ($this->ranges[$name] === 'date') {
                $query = $query->where($name, '<', (new \DateTimeImmutable($value))->modify('+1 day')->format('Y-m-d'));
            } else {
                $query = $query->where($name, '<=', $value);
            }
        }
        return $query;
    }

    private function ordered(QueryBuilder $query): QueryBuilder
    {
        $params = $this->parameters();
        $names = $this->names();

        if ($this->group !== null && $params['sort'] !== $this->group) {
            $query = $query->orderBy($this->group);
        }
        return DataTable::ordered($query, $names, $params['sort'] === '' ? $names[0] : $params['sort'], $params['direction']);
    }

    /** @return array{total:int,page:int,perPage:int,rows:list<array<string,mixed>>,totals?:array<string,mixed>} */
    public function data(): array
    {
        $query = $this->filtered();
        $total = $query->count();
        $page = $this->parameters()['page'];
        $perPage = $this->parameters()['size'];
        $rows = $this->enrich($this->ordered($query)->limit($perPage)->offset(($page - 1) * $perPage)->get());
        $data = \compact('total', 'page', 'perPage', 'rows');
        foreach ($this->totals as $column => $operation) {
            $data['totals'][$column] = $operation === 'count' ? $total : $query->{$operation}($column);
        }
        return $data;
    }

    public function json(): JsonResponse
    {
        return new JsonResponse($this->data(), headers: ['Cache-Control' => 'private, no-store']);
    }

    /** @return \Generator<int,list<string>> */
    public function exportRows(): \Generator
    {
        $query = $this->ordered($this->filtered());
        $columns = \array_values($this->columns);
        yield \array_map(fn(TableColumn $column): string => $this->translated($column->label), $columns);
        $batch = [];
        foreach ($query->cursor() as $row) {
            $batch[] = $row;
            if (\count($batch) === 100) {
                foreach ($this->enrich($batch) as $item) {
                    yield \array_map(static fn(TableColumn $column): string => $column->display($item), $columns);
                }
                $batch = [];
            }
        }
        foreach ($this->enrich($batch) as $row) {
            yield \array_map(static fn(TableColumn $column): string => $column->display($row), $columns);
        }
    }

    public function csv(): StreamResponse
    {
        $rows = $this->exportRows();
        $rows->rewind();

        return new StreamResponse(static function () use ($rows): void {
            $output = \fopen('php://output', 'wb');
            if (!$output) {
                throw new \RuntimeException('CSV output unavailable.');
            }
            try {
                foreach ($rows as $row) {
                    $cells = \array_map(static fn(string $cell): string => \preg_match('/\A(?:[\x00-\x20]*[=+\-@]|[\t\r\n])/', $cell) ? "'" . $cell : $cell, $row);
                    if (\fputcsv($output, $cells, escape: '') === false) {
                        throw new \RuntimeException('CSV write failed.');
                    }
                }
            } finally {
                \fclose($output);
            }
        }, headers: ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="' . $this->name . '.csv"', 'Cache-Control' => 'private, no-store']);
    }

    public function xlsx(): Response
    {
        return new Response(Spreadsheet::encode($this->exportRows()), headers: [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="' . $this->name . '.xlsx"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function pdf(): Response
    {
        return (new Pdf())->report($this->translated($this->title), $this->exportRows(), $this->name . '.pdf');
    }

    public function respond(): Response
    {
        $format = $this->parameter('export');
        if ($format !== '') {
            if (!\in_array($format, $this->exports, true)) {
                throw HttpException::badRequest('Export unavailable.');
            }

            return match ($format) {
                'csv' => $this->csv(), 'xlsx' => $this->xlsx(), default => $this->pdf()
            };
        }
        if ($this->request?->header('Accept') === 'application/json') {
            return $this->json();
        }

        return (new Response($this->render(), headers: ['Cache-Control' => 'private, no-store', 'Vary' => 'Accept']))->withContentType('text/html');
    }

    /** @param array<string,string|int> $changes */
    private function url(array $changes): string
    {
        $params = $changes + $this->parameters();
        if ($params['sort'] === '') {
            unset($params['sort'], $params['direction']);
        }
        $endpoint = $this->endpoint ?? $this->path();

        return self::e($endpoint . (\str_contains($endpoint, '?') ? '&' : '?') . \http_build_query($params, '', '&', PHP_QUERY_RFC3986));
    }

    private function actionFields(TableAction $action): string
    {
        return $this->token() . ($action->method === 'POST' ? ''
            : '<input type="hidden" name="_method" value="' . self::e($action->method) . '">');
    }

    private function controls(): string
    {
        $params = $this->parameters();
        $html = '<div class="laika-tools">';
        if ($this->filters || $this->searchColumns() || $this->sizes || $this->ranges) {
            $html .= '<form method="get" data-laika-search action="' . self::e($this->endpoint ?? $this->path()) . '">';
            if ($this->searchColumns()) {
                $html .= '<label>' . $this->caption('Search') . '<input type="search" name="search" value="' . self::e($params['search']) . '"' . $this->style('input') . '></label>';
            }
            if ($this->columnSearch) {
                foreach ($this->searchColumns() as $name) {
                    $html .= '<label>' . $this->caption($this->columns[$name]->label) . '<input type="search" name="column[' . $name . ']" value="' . self::e($params['column'][$name] ?? '') . '"' . $this->style('input') . '></label>';
                }
            }
            foreach ($this->ranges as $name => $type) {
                foreach (['from','to'] as $side) {
                    $html .= '<label>' . $this->caption($this->columns[$name]->label ?? $name) . ' ' . $this->caption($side) . '<input type="' . $type . '"' . ($type === 'number' ? ' step="any"' : '') . ' name="' . $side . '[' . $name . ']" value="' . self::e($params[$side][$name] ?? '') . '"' . $this->style('input') . '></label>';
                }
            }
            if ($this->sizes) {
                $html .= '<label>' . $this->caption('Rows per page') . '<select name="size"' . $this->style('select') . '>';
                foreach (\array_unique([$this->size, ...$this->sizes]) as $size) {
                    $html .= '<option' . ($params['size'] === $size ? ' selected' : '') . '>' . $size . '</option>';
                }
                $html .= '</select></label>';
            }
            foreach ($this->filters as $name => $options) {
                $html .= '<label>' . $this->caption($this->columns[$name]->label ?? \ucfirst(\str_replace('_', ' ', $name))) . '<select name="filter[' . $name . ']"' . $this->style('select') . '><option value="">' . $this->caption('All') . '</option>';
                foreach ($options as $key => $label) {
                    $selected = ($params['filter'][$name] ?? '') === (string) $key ? ' selected' : '';
                    $html .= '<option value="' . self::e((string) $key) . '"' . $selected . '>' . $this->caption($label) . '</option>';
                }
                $html .= '</select></label>';
            }
            if ($params['sort'] !== '') {
                $html .= '<input type="hidden" name="sort" value="' . self::e($params['sort']) . '"><input type="hidden" name="direction" value="' . $params['direction'] . '">';
            }
            $html .= '<button type="submit"' . $this->style('button') . '>' . $this->caption('Apply') . '</button></form>';
        }
        if ($this->customize) {
            $html .= '<details data-customize><summary>' . $this->caption('Columns') . '</summary>';
            foreach ($this->columns as $column) {
                $html .= '<div data-choice="' . $column->name . '"><label><input type="checkbox" checked>' . $this->caption($column->label) . '</label>'
                    . '<button type="button" data-move="-1" aria-label="' . $this->caption('Move left') . '">←</button><button type="button" data-move="1" aria-label="' . $this->caption('Move right') . '">→</button>'
                    . '<input aria-label="' . $this->caption('Width') . '" type="range" min="60" max="640" value="160"></div>';
            }
            $html .= '</details>';
        }
        if ($this->print) {
            $html .= '<button type="button" data-print>' . $this->caption('Print') . '</button>';
        }
        foreach ($this->exports as $format) {
            $html .= '<a' . $this->style('link') . ' href="' . $this->url(['export' => $format]) . '">' . \strtoupper($format) . '</a>';
        }
        if ($this->bulk) {
            $html .= '<form id="laika-bulk-' . $this->name . '" method="post" data-laika-bulk>' . $this->token();
            foreach ($this->bulk as $rule) {
                $html .= '<button type="submit" formaction="' . self::e($rule->target()) . '"' . $this->confirmation($rule) . $this->style('button') . '>' . $this->icon($rule->icon) . $this->caption($rule->label) . '</button>';
            }
            $html .= ($this->selectionLimit ? '<span data-count></span><button type="button" data-clear>' . $this->caption('Clear selection') . '</button>' : '') . '</form>';
        }

        return $html . '</div>';
    }

    private function confirmation(TableAction $action): string
    {
        return $action->confirm === null ? '' : ' data-confirm="' . $this->caption($action->confirm) . '"';
    }

    private function headings(): string
    {
        $params = $this->parameters();
        $html = $this->bulk ? '<th scope="col"><input type="checkbox" data-laika-all aria-label="' . $this->caption('Select all rows') . '"></th>' : '';
        foreach ($this->columns as $column) {
            $label = $this->caption($column->label);
            $aria = '';
            if ($column->sortable) {
                $active = $params['sort'] === $column->name;
                $asc = $params['direction'] === 'asc';
                if ($active) {
                    $aria = ' aria-sort="' . ($asc ? 'ascending' : 'descending') . '"';
                }
                $target = $this->url(['sort' => $column->name, 'direction' => $active && $asc ? 'desc' : 'asc', 'page' => 1]);
                $label = '<a data-laika-page href="' . $target . '">' . $label . ($active ? ($asc ? ' ↑' : ' ↓') : ' ↕') . '</a>';
            }
            $html .= '<th scope="col" data-col="' . $column->name . '"' . $aria . '>' . $label . '</th>';
        }

        return $html . ($this->actions ? '<th scope="col">' . $this->caption('Actions') . '</th>' : '');
    }

    /** @param array<string,mixed> $row */
    private function row(array $row): string
    {
        $html = '<tr>';
        if ($this->bulk) {
            $id = $row[$this->names()[0]] ?? null;
            if (!\is_string($id) && !\is_int($id)) {
                throw new \LogicException('Bulk selection requires a unique ID in the first column.');
            }
            $allowed = [];
            foreach (\array_values($this->bulk) as $index => $rule) {
                if ($rule->allowed($row)) {
                    $allowed[] = $index;
                }
            }
            $html .= '<td><input type="checkbox" name="ids[]" form="laika-bulk-' . $this->name . '" value="' . self::e((string) $id) . '" aria-label="' . $this->caption('Select row') . ' ' . self::e((string) $id) . '" data-laika-allowed="' . \implode(',', $allowed) . '"' . ($allowed ? '' : ' disabled') . '></td>';
        }
        foreach ($this->columns as $column) {
            $value = self::e($column->display($row));
            $html .= '<td data-col="' . $column->name . '"' . $this->style('cell', $column->class) . '>';
            $html .= $column->badge ? '<span' . $this->style('badge') . '>' . $value . '</span>' : $value;
            $editor = $column->editor;
            if ($editor && $editor->allowed($row)) {
                $html .= '<details data-inline><summary>' . $this->caption('Edit') . '</summary><form method="post" action="' . self::e(self::local($editor->target($row))) . '">' . $this->actionFields($editor)
                    . '<input aria-label="' . $this->caption($column->label) . '" name="' . $column->name . '" value="' . self::e((string) ($row[$column->name] ?? '')) . '"><button type="submit">' . $this->caption('Save') . '</button></form></details>';
            }
            if ($this->detail && $column->name === $this->names()[0]) {
                $html .= '<details data-row-detail><summary>' . $this->caption('Details') . '</summary>' . self::e(($this->detail)($row)) . '</details>';
            }
            $html .= '</td>';
        }
        if ($this->actions) {
            $html .= '<td><div class="laika-actions">';
            foreach ($this->actions as $action) {
                if (!$action->allowed($row)) {
                    continue;
                }
                $url = self::e(self::local($action->target($row)));
                $label = $this->icon($action->icon) . $this->caption($action->label);
                $html .= $action->method === 'GET'
                    ? '<a href="' . $url . '"' . $this->confirmation($action) . $this->style('link') . '>' . $label . '</a>'
                    : '<form method="post" action="' . $url . '">' . $this->actionFields($action) . '<button type="submit"' . $this->confirmation($action) . $this->style('button') . '>' . $label . '</button></form>';
            }
            $html .= '</div></td>';
        }

        return $html . '</tr>';
    }

    private function pagination(int $page, int $total): string
    {
        $last = \max(1, (int) \ceil($total / $this->parameters()['size']));
        $html = '<nav class="laika-pages" aria-label="' . $this->caption('Pagination') . '"><span>' . $this->caption('Total') . ' ' . $total . '</span>';
        $link = fn(int $number, string $label): string => '<a data-laika-page href="' . $this->url(['page' => $number]) . '"' . $this->style('link') . '>' . $label . '</a>';
        if ($page > 1) {
            $html .= $link(\min($page - 1, $last), $this->caption('Previous'));
        }
        $start = \max(1, \min($last - 4, $page - 2));
        for ($i = $start; $i <= \min($last, $start + 4); ++$i) {
            $html .= $i === $page ? '<strong aria-current="page">' . $i . '</strong>' : $link($i, (string) $i);
        }
        if ($page < $last) {
            $html .= $link($page + 1, $this->caption('Next'));
        }

        return $html . '</nav>';
    }

    public function render(): string
    {
        $data = $this->data();
        $controls = $this->controls();
        $table = '<div class="laika-scroll"' . ($this->sticky ? ' data-sticky' : '') . '><table' . $this->style('table') . '><caption>' . $this->caption($this->title) . '</caption><thead><tr>' . $this->headings() . '</tr></thead><tbody>';
        $count = \count($this->columns) + (int) (bool) $this->actions + (int) (bool) $this->bulk;
        $previous = null;
        foreach ($data['rows'] as $i => $row) {
            if ($this->group !== null && ($i === 0 || $previous !== $row[$this->group])) {
                $previous = $row[$this->group];
                $table .= '<tr><th scope="rowgroup" colspan="' . $count . '">' . self::e($this->columns[$this->group]->display($row)) . '</th></tr>';
            }
            $table .= $this->row($row);
        }
        if (!$data['rows']) {
            $table .= '<tr><td colspan="' . $count . '">' . $this->caption('No results') . '</td></tr>';
        }
        $table .= '</tbody>';
        if (isset($data['totals'])) {
            $table .= '<tfoot><tr>' . ($this->bulk ? '<td></td>' : '');
            foreach ($this->columns as $name => $column) {
                $table .= '<td data-col="' . $name . '">';
                if (isset($this->totals[$name])) {
                    $table .= $this->caption(\ucfirst($this->totals[$name])) . ' ' . self::e((string) $data['totals'][$name]);
                }
                $table .= '</td>';
            }
            $table .= ($this->actions ? '<td></td>' : '') . '</tr></tfoot>';
        }
        $table .= '</table></div>';
        $pagination = $this->pagination($data['page'], $data['total']);
        $body = $this->view === null ? $controls . $table . $pagination : $this->manager()->render($this->view, \compact('controls', 'table', 'pagination', 'data'));

        return '<section data-laika-table="' . $this->name . '" data-current="' . $this->url([]) . '" data-refresh="' . $this->refresh . '" data-selection="' . $this->selectionLimit . '"' . ($this->preferences !== null ? ' data-preferences="' . self::e($this->preferences) . '"' : '') . $this->style('datatable', 'laika-' . $this->theme) . ($this->async ? ' data-laika-ajax data-laika-error="' . $this->caption('Request failed') . '"' : '') . '>' . $body . '<output aria-live="polite"></output></section>';
    }
}
