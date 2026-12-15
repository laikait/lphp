<?php

declare(strict_types=1);

namespace App\Engine\Presentation;

use App\Engine\Cache\Cache;
use App\Engine\Database\Query\QueryBuilder;
use App\Engine\Http\HttpException;
use App\Engine\Http\Request;

/** Optional controls on Table. */
trait TableFeatures
{
    /** @var array<string,mixed> */
    private array $features = [];
    /** @var array<string,list<string>> */
    private array $aggregates = [];
    /** @var array<string,\Closure(QueryBuilder,string):QueryBuilder> */
    private array $plugins = [];
    /** @var (\Closure(array<string,mixed>):array<int,array<string,scalar|null>>)|null */
    private ?\Closure $children = null;
    /** @var (\Closure(array<string,mixed>):string)|null */
    private ?\Closure $rowStyle = null;
    /** @var (\Closure(iterable<list<string>>):PdfDocument)|null */
    private ?\Closure $report = null;
    private ?Cache $resultCache = null;
    private string $scope = '';
    private int $ttl = 0;

    private ?Form $bulkFields = null;
    private ?Form $creation = null;

    public function bulkFields(Form $form): self
    {
        $this->bulkFields = $form;
        return $this;
    }

    public function createForm(Form $form): self
    {
        $this->creation = $form;
        return $this;
    }

    /** @param \Closure(array<string,mixed>):Form $make */
    public function inlineForm(\Closure $make): self
    {
        $this->last()->form = $make;
        return $this;
    }

    /** @param \Closure(TableColumn):void $configure */
    public function columnPlugin(\Closure $configure): self
    {
        $configure($this->last());
        return $this;
    }

    /** @param list<array<string,mixed>> $rows */
    private function subtotalRow(array $rows): string
    {
        if (!$rows || !isset($this->features['subtotals'])) {
            return '';
        }
        $html = '<tr class="laika-subtotal">' . ($this->bulk ? '<td></td>' : '');
        foreach ($this->columns as $column => $definition) {
            $html .= '<td data-col="' . $column . '">';
            if ($column === $this->names()[0]) {
                $html .= $this->caption('Subtotal');
            }
            $values = \array_filter(\array_column($rows, $column), 'is_numeric');
            foreach ($this->aggregates[$column] ?? [] as $op) {
                $number = match ($op) {
                    'count' => \count($rows),
                    'avg' => $values ? \round(\array_sum($values) / \count($values), 2) : '',
                    'max' => $values ? \max($values) : '',
                    'min' => $values ? \min($values) : '',
                    default => \array_sum($values),
                };
                $html .= '<div>' . $this->caption(\ucfirst($op)) . ' ' . self::e((string) $number) . '</div>';
            }
            $html .= '</td>';
        }
        return $html . ($this->actions ? '<td></td>' : '') . '</tr>';
    }

    public function bengali(): self
    {
        $labels = [
            'Apply' => 'প্রয়োগ',
            'Search' => 'খুঁজুন',
            'Filters' => 'ফিল্টার',
            'Sort' => 'সাজান',
            'Share' => 'শেয়ার',
            'Views' => 'ভিউ',
            'Today' => 'আজ',
            'Yesterday' => 'গতকাল',
            'Last month' => 'গত মাস',
            'View name' => 'ভিউয়ের নাম',
            'Actions' => 'কাজ',
            'Edit' => 'সম্পাদনা',
            'Save' => 'সংরক্ষণ',
            'Cancel' => 'বাতিল',
            'Total' => 'মোট',
            'Next' => 'পরবর্তী',
            'Page' => 'পৃষ্ঠা',
            'Go' => 'যান',
            'First' => 'প্রথম',
            'Last' => 'শেষ',
            'Previous' => 'আগের',
            'Condition' => 'শর্ত',
            'Remove' => 'সরান',
            'Rows per page' => 'প্রতি পাতায় সারি',
            'All matching' => 'মিলে যাওয়া সব',
            'No results' => 'কোনো ফলাফল নেই',
            'Request failed' => 'অনুরোধ ব্যর্থ হয়েছে',
            'Columns' => 'কলাম',
            'Column' => 'কলাম',
            'Density' => 'ঘনত্ব',
            'Fullscreen' => 'পূর্ণ পর্দা',
            'Value' => 'মান',
            'End' => 'শেষ',
            'Move' => 'সরান',
            'Expand' => 'বিস্তারিত',
            'Subtotal' => 'উপমোট',
            'Sum' => 'যোগফল',
            'Avg' => 'গড়',
            'Details' => 'বিস্তারিত',
            'All' => 'সব',
            'Print' => 'প্রিন্ট',
            'Clear selection' => 'নির্বাচন মুছুন',
            'Select row' => 'সারি নির্বাচন',
            'Select all rows' => 'সব সারি নির্বাচন',
            'Pagination' => 'পৃষ্ঠা',
            'from' => 'থেকে',
            'to' => 'পর্যন্ত',
            'Width' => 'প্রস্থ',
            'Link copied' => 'লিংক কপি হয়েছে',
            'compact' => 'সংক্ষিপ্ত',
            'comfortable' => 'স্বাভাবিক',
            'spacious' => 'প্রশস্ত',
            'equals' => 'সমান',
            'not' => 'অসমান',
            'between' => 'মধ্যে',
            'contains' => 'রয়েছে',
            'empty' => 'ফাঁকা',
            'gt' => 'বেশি',
            'lt' => 'কম',
            'and' => 'এবং',
            'or' => 'অথবা',
            'asc' => 'ঊর্ধ্বক্রম',
            'desc' => 'নিম্নক্রম',
            'Pin' => 'স্থির করুন',
            'Direction' => 'ক্রম',
            'Operator' => 'তুলনা',
            'Join' => 'সংযোগ',
            'Views unavailable' => 'ভিউ পাওয়া যায়নি',
            'Choose distinct columns' => 'আলাদা কলাম বেছে নিন',
            'Move left' => 'বামে সরান',
            'Move right' => 'ডানে সরান',
            'Count' => 'সংখ্যা',
            'Max' => 'সর্বোচ্চ',
            'Min' => 'সর্বনিম্ন',
            'left' => 'বাম',
            'right' => 'ডান',

        ];
        $this->translate(static fn(string $label): string => $labels[$label] ?? $label);
        return $this->feature('labels', $labels);
    }

    private function feature(string $key, mixed $value = true): self
    {
        $this->features[$key] = $value;
        return $this;
    }

    public function preset(string|\Closure $name): self
    {
        if ($name instanceof \Closure) {
            $name($this);
            return $this;
        }
        if (!\in_array($name, ['modern', 'compact', 'comfortable', 'spacious'], true)) {
            throw new \InvalidArgumentException('Unknown table preset.');
        }
        return $this->feature('density', $name === 'modern' ? 'comfortable' : $name)->responsive()->fullscreen()->ajax();
    }

    /** @param list<array{string,string,string,string,string}> $rules */
    public function filterPreset(string $label, array $rules): self
    {
        $this->features['presets'][$label] = $rules;
        return $this->advancedFilters();
    }

    public function chart(string $category, string $measure): self
    {
        $this->databaseColumn($category);
        $this->databaseColumn($measure);
        return $this->feature('chart', [$category, $measure]);
    }

    public function rowNumbers(): self
    {
        return $this->feature('numbers');
    }

    public function resizable(): self
    {
        $this->customize = true;
        return $this->feature('resize');
    }

    public function freeze(string $column, string $side = 'left'): self
    {
        if (!isset($this->columns[$column]) || !\in_array($side, ['left', 'right'], true)) {
            throw new \InvalidArgumentException('Choose a column and left or right.');
        }
        $this->features['freeze'][$column] = $side;
        return $this;
    }

    public function states(string $empty, string $error): self
    {
        return $this->feature('empty', $empty)->feature('error', $error);
    }

    public function savedViews(string $key, ?string $endpoint = null): self
    {
        if ($key === '') {
            throw new \InvalidArgumentException('Scope views to a user and workspace.');
        }
        return $this->feature('views', $key)->feature('store', $endpoint === null ? null : $this->destination($endpoint));
    }

    public function socket(string $url, string $channel): self
    {
        if (!\preg_match('~^wss?://~', $url) || !\filter_var($url, FILTER_VALIDATE_URL)) {
            throw new \InvalidArgumentException('Invalid socket address.');
        }
        return $this->feature('socket', [$url, \hash('sha256', $channel)])->highlightChanges()->ajax();
    }

    public function tree(string $parent): self
    {
        $this->databaseColumn($parent);
        return $this->feature('tree', $parent);
    }

    /** @param \Closure(array<string,mixed>):array<int,array<string,scalar|null>> $load */
    public function children(\Closure $load): self
    {
        $this->children = $load;
        return $this;
    }

    /** @param \Closure(array<string,mixed>):string $class */
    public function rowClass(\Closure $class): self
    {
        $this->rowStyle = $class;
        return $this;
    }

    public function versioned(string $column): self
    {
        $this->databaseColumn($column);
        return $this->feature('version', $column);
    }

    public static function checkVersion(Request $request, string|int $version): void
    {
        $value = $request->input('_version');
        if (!\is_scalar($value) || (string) $value !== (string) $version) {
            throw new HttpException(409, 'This record changed. Reload before saving.');
        }
    }

    /** @param array<string,string|int|float> $parameters */
    public function reorderable(string $endpoint, array $parameters = [], string $column = 'position'): self
    {
        $this->databaseColumn($column);
        return $this->feature('position', $column)->feature('move', $this->destination($endpoint, $parameters));
    }

    public function pivot(string $row, string $column, string $measure): self
    {
        foreach ([$row, $column, $measure] as $name) {
            $this->databaseColumn($name);
        }
        return $this->feature('pivot', [$row, $column, $measure]);
    }

    /** @param \Closure(iterable<list<string>>):PdfDocument $make */
    public function pdfReport(\Closure $make): self
    {
        $this->report = $make;
        return $this;
    }

    public function cache(Cache $cache, string $scope, int $seconds = 60): self
    {
        if ($scope === '' || $seconds < 1) {
            throw new \InvalidArgumentException('Supply a query scope and positive lifetime.');
        }
        $this->resultCache = $cache;
        $this->scope = $scope;
        $this->ttl = $seconds;
        return $this;
    }

    /** @param array<string,list<string>> $groups */
    public function multiFilter(string $column, array $groups): self
    {
        $this->databaseColumn($column);
        $this->features['groups'][$column] = $groups;
        return $this;
    }

    /** @param \Closure(QueryBuilder,string):QueryBuilder $apply */
    public function filterPlugin(string $name, \Closure $apply): self
    {
        $this->plugins[self::identifier($name)] = $apply;
        $this->features['plugins'][] = $name;
        return $this;
    }

    public function inputType(string $type): self
    {
        if (!\in_array($type, ['text', 'number', 'date', 'time', 'email', 'color', 'datetime-local'], true)) {
            throw new \InvalidArgumentException('Invalid cell input type.');
        }
        $this->last()->input = $type;
        return $this;
    }

    private function visual(string $type, int $size = 1): self
    {
        $column = $this->last();
        $column->visual = $type;
        $column->scale = \max(1, \min(1000000000, $size));
        return $this->feature('visual');
    }

    public function date(string $format = 'Y-m-d'): self
    {
        return $this->format(static function (mixed $value) use ($format): string {
            if (!\is_string($value) || $value === '') {
                return '';
            }
            try {
                return (new \DateTimeImmutable($value))->format($format);
            } catch (\Exception) {
                return $value;
            }
        });
    }

    public function responsive(): self
    {
        return $this->feature('responsive');
    }

    public function fullscreen(): self
    {
        return $this->feature('fullscreen');
    }

    public function advancedFilters(): self
    {
        return $this->feature('advancedFilters');
    }

    public function multiSort(): self
    {
        return $this->feature('multiSort');
    }

    public function actionMenu(): self
    {
        return $this->feature('actionMenu');
    }

    public function selectAllMatching(): self
    {
        return $this->feature('selectAllMatching')->crossPageSelection();
    }

    public function summary(): self
    {
        return $this->feature('summary');
    }

    public function subtotals(): self
    {
        return $this->feature('subtotals');
    }

    public function selectableExports(): self
    {
        return $this->feature('selectableExports');
    }

    public function highlightChanges(): self
    {
        return $this->feature('highlightChanges')->ajax();
    }

    public function image(int $size = 40): self
    {
        return $this->visual('image', $size);
    }

    public function avatar(): self
    {
        return $this->visual('avatar');
    }

    public function boolean(): self
    {
        return $this->visual('boolean');
    }

    public function toggle(): self
    {
        return $this->visual('toggle');
    }

    public function progress(int $maximum = 100): self
    {
        return $this->visual('progress', $maximum);
    }

    public function rating(int $maximum = 5): self
    {
        return $this->visual('rating', $maximum);
    }

    public function relativeTime(): self
    {
        return $this->visual('relativeTime');
    }

    public function copyable(): self
    {
        return $this->visual('copyable');
    }

    public function link(): self
    {
        return $this->visual('link');
    }

    public function tags(): self
    {
        return $this->visual('tags');
    }

    public function file(): self
    {
        return $this->visual('file');
    }

    public function color(): self
    {
        return $this->visual('color');
    }

    public function sparkline(): self
    {
        return $this->visual('sparkline');
    }

    public function qrCode(int $size = 96): self
    {
        return $this->visual('qrCode', $size);
    }

    /** @return array<string,string> */
    private function extraParameters(): array
    {
        $extra = [];
        foreach (['rules' => 'advancedFilters', 'order' => 'multiSort', 'after' => 'cursorPagination', 'before' => 'cursorPagination', 'facets' => 'groups', 'custom' => 'plugins'] as $key => $feature) {
            if (isset($this->features[$feature]) && ($value = $this->parameter($key)) !== '') {
                if (\strlen($value) > 8192) {
                    throw HttpException::badRequest('Table options too long.');
                }
                $extra[$key] = $value;
            }
        }
        return $extra;
    }

    /** @return array<mixed> */
    private function option(string $key): array
    {
        $raw = $this->extraParameters()[$key] ?? '[]';
        $result = \json_decode($raw, true, 6);
        if (!\is_array($result) || \count($result) > 20) {
            throw HttpException::badRequest('Invalid table options.');
        }
        return $result;
    }

    public function matching(): QueryBuilder
    {
        return $this->filtered();
    }

    private function applyRules(QueryBuilder $query): QueryBuilder
    {
        foreach ($this->option('custom') as $name => $value) {
            if (!isset($this->plugins[$name]) || !\is_string($value)) {
                throw HttpException::badRequest('Invalid filter plugin.');
            }
            $query = ($this->plugins[$name])($query, $value);
        }
        foreach ($this->option('facets') as $name => $values) {
            $groups = $this->features['groups'][$name] ?? null;
            if (!$groups || !\is_array($values) || !\array_is_list($values) || \count($values) > 100) {
                throw HttpException::badRequest('Unknown filter.');
            }
            $allowed = \array_merge(...\array_values($groups));
            foreach ($values as $value) {
                if (!\is_string($value) || !\in_array($value, $allowed, true)) {
                    throw HttpException::badRequest('Invalid option.');
                }
            }
            if ($values) {
                $query = $query->whereIn((string) $name, $values);
            }
        }
        $rules = $this->option('rules');
        if (!$rules) {
            return $query;
        }
        // Always nest disjunctions inside the original scoped query.
        return $query->where(function (QueryBuilder $group) use ($rules): QueryBuilder {
            foreach (\array_values($rules) as $i => $rule) {
                if (!\is_array($rule) || !\array_is_list($rule) || \count($rule) !== 5 || \count(\array_filter($rule, 'is_string')) !== 5) {
                    throw HttpException::badRequest('Invalid filter condition.');
                }
                [$join, $name, $op, $value, $end] = $rule;
                if (!\in_array($join, ['and','or'], true) || !\in_array($name, $this->names(), true)) {
                    throw HttpException::badRequest('Invalid filter column.');
                }
                $condition = static fn(QueryBuilder $q): QueryBuilder => match ($op) {
                    'equals' => $q->where($name, '=', $value),
                    'not' => $q->where($name, '<>', $value),
                    'contains' => $q->where($name, 'like', '%' . $value . '%'),
                    'between' => $q->whereBetween($name, $value, $end),
                    'empty' => $q->whereNull($name)->orWhere($name, '=', ''),
                    'gt', 'lt' => $q->where($name, $op === 'gt' ? '>' : '<', $value),
                    default => throw HttpException::badRequest('Unknown filter operator.'),
                };
                $group = $i > 0 && $join === 'or' ? $group->orWhere($condition) : $group->where($condition);
            }
            return $group;
        });
    }

    private function featureAttributes(): string
    {
        if (!$this->features) {
            return '';
        }
        $options = $this->features + ['columns' => $this->names(), 'sortable' => \array_keys(\array_filter($this->columns, static fn(TableColumn $c): bool => $c->sortable))];
        $options['dates'] = \array_keys(\array_filter($this->ranges, static fn(string $type): bool => $type === 'date'));
        return ' data-grid="' . self::e(\json_encode($options, JSON_THROW_ON_ERROR)) . '"';
    }

    /** @param array<string,mixed> $row */
    private function rowAttributes(array $row): string
    {
        $attrs = $this->rowStyle ? ' class="' . self::e(($this->rowStyle)($row)) . '"' : '';
        if ($this->features) {
            $attrs .= ' data-key="' . self::e((string) $row[$this->names()[0]]) . '"';
            if (isset($this->features['tree'])) {
                $attrs .= ' data-parent="' . self::e((string) $row[$this->features['tree']]) . '"';
            }
        }
        return $attrs;
    }

    /** @param array<string,mixed> $row */
    private function childTable(array $row): string
    {
        $rows = $this->children ? ($this->children)($row) : [];
        if (!$rows) {
            return '';
        }
        $names = \array_keys(\reset($rows));
        $html = '<details data-row-detail><summary>' . $this->caption('Details') . '</summary><table><thead><tr>';
        foreach ($names as $name) {
            $html .= '<th scope="col">' . self::e((string) $name) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($rows as $child) {
            $html .= '<tr>';
            foreach ($names as $name) {
                $html .= '<td>' . self::e((string) ($child[$name] ?? '')) . '</td>';
            }
            $html .= '</tr>';
        }
        return $html . '</tbody></table></details>';
    }

    /** @return list<string> */
    private function exportList(string $key): array
    {
        $raw = $this->request?->query($key);
        if (!isset($this->features['selectableExports']) || $raw === null) {
            return [];
        }
        if (!\is_array($raw) || !$raw || !\array_is_list($raw) || \count($raw) > 900 || \count(\array_filter($raw, 'is_string')) !== \count($raw)) {
            throw HttpException::badRequest('Invalid export selection.');
        }
        return \array_values(\array_unique($raw));
    }
}
