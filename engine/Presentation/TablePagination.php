<?php

declare(strict_types=1);

namespace App\Engine\Presentation;

use App\Engine\Cache\Cache;
use App\Engine\Database\Query\QueryBuilder;
use App\Engine\Http\HttpException;

/** Pagination options and keyset navigation shared by HTML and JSON tables. */
trait TablePagination
{
    private ?Cache $countCache = null;
    private string $countScope = '';
    private int $countTtl = 60;
    /** @var int|(\Closure(QueryBuilder):int)|null */
    private int|\Closure|null $estimate = null;
    private ?PaginationDiagnostics $diagnostics = null;

    public function simplePagination(): self
    {
        unset($this->features['cursorPagination'], $this->features['cursorOrder'], $this->features['infiniteScroll'], $this->features['virtualScroll']);
        return $this->withoutTotal();
    }

    public function cursorPagination(?string $column = null, string $direction = 'asc'): self
    {
        if (!\in_array($direction, ['asc','desc'], true)) {
            throw new \InvalidArgumentException('Use asc or desc for cursor order.');
        }
        if ($column !== null) {
            self::identifier($column);
        }
        return $this->feature('cursorPagination')->feature('cursorOrder', [$column, $direction]);
    }

    public function infiniteScroll(): self
    {
        if (!isset($this->features['cursorPagination'])) {
            $this->cursorPagination();
        }
        return $this->feature('infiniteScroll')->ajax();
    }

    public function virtualScroll(int $pages = 3): self
    {
        if ($pages < 3 || $pages > 20) {
            throw new \InvalidArgumentException('Keep between 3 and 20 virtual pages.');
        }
        return $this->feature('virtualScroll', $pages)->infiniteScroll();
    }

    public function withoutTotal(): self
    {
        $this->estimate = null;
        return $this->feature('totalMode', 'none');
    }

    /** @param int|\Closure(QueryBuilder):int $estimate */
    public function estimatedTotal(int|\Closure $estimate): self
    {
        $this->estimate = $estimate;
        return $this->feature('totalMode', 'estimate');
    }

    public function cacheTotal(Cache $cache, string $scope, int $seconds = 60): self
    {
        if ($scope === '' || $seconds < 1) {
            throw new \InvalidArgumentException('Supply a query scope and positive lifetime.');
        }
        $this->countCache = $cache;
        $this->countScope = $scope;
        $this->countTtl = $seconds;
        return $this;
    }

    public function jumpToPage(): self
    {
        return $this->feature('jump');
    }

    public function paginationPreset(string $style): self
    {
        if (!\in_array($style, ['standard', 'compact', 'full'], true)) {
            throw new \InvalidArgumentException('Choose standard, compact or full pagination.');
        }
        return $this->feature('pager', $style);
    }

    public function diagnosePagination(PaginationDiagnostics $diagnostics): self
    {
        $this->diagnostics = $diagnostics;
        return $this;
    }

    private function pageTotal(QueryBuilder $query): ?int
    {
        $mode = $this->features['totalMode'] ?? 'exact';
        if ($mode === 'none') {
            return null;
        }
        $compute = function () use ($query): int {
            $estimate = $this->estimate;
            if ($estimate === null) {
                $start = \hrtime(true);
                $total = $query->count();
                $this->diagnostics?->record($query, 'count', $start);
                return $total;
            }
            $value = $estimate instanceof \Closure ? $estimate($query) : $estimate;
            if ($value < 0) {
                throw new \InvalidArgumentException('Estimated totals must be nonnegative.');
            }
            return $value;
        };
        if (!$this->countCache) {
            return $compute();
        }
        $key = \hash('sha256', \serialize([$this->countScope, $this->name, $mode, \is_int($this->estimate) ? $this->estimate : null, $query->compile()]));
        return $this->countCache->remember('table.total.' . $key, $compute, $this->countTtl);
    }

    /** @return array{string,string,string} */
    private function cursorOrder(): array
    {
        $key = $this->names()[0];
        [$column,$direction] = $this->features['cursorOrder'];
        $column ??= $key;
        $this->databaseColumn($column);
        return [$column,$direction,$key];
    }

    private function orderCursor(QueryBuilder $query, bool $reverse): QueryBuilder
    {
        [$column,$direction,$key] = $this->cursorOrder();
        if ($reverse) {
            $direction = $direction === 'asc' ? 'desc' : 'asc';
        }
        $query = $query->select(...$this->names())->orderBy($column, $direction);
        return $column === $key ? $query : $query->orderBy($key, $direction);
    }

    /** @param array<string,mixed> $row */
    private function cursorToken(array $row): string
    {
        [$column,$direction,$key] = $this->cursorOrder();
        if (!isset($row[$key],$row[$column]) || (string) $row[$key] === '') {
            throw new \LogicException('Cursor keys and sort values must be non-null and keys cannot be empty.');
        }
        if ($column === $key) {
            return (string) $row[$key];
        }
        $json = \json_encode([$column,$direction,(string) $row[$column],(string) $row[$key]], JSON_THROW_ON_ERROR);
        return \rtrim(\strtr(\base64_encode($json), '+/', '-_'), '=');
    }

    private function seek(QueryBuilder $query, string $token, bool $reverse): QueryBuilder
    {
        [$column,$direction,$key] = $this->cursorOrder();
        $op = ($direction === 'asc') !== $reverse ? '>' : '<';
        if ($key === $column) {
            return $query->where($key, $op, $token);
        }
        $json = \base64_decode(\strtr($token, '-_', '+/'), true);
        $parts = $json === false ? null : \json_decode($json, true, 3);
        if (!\is_array($parts) || !\array_is_list($parts) || \count($parts) !== 4 || $parts[0] !== $column || $parts[1] !== $direction || !\is_string($parts[2]) || !\is_string($parts[3]) || $parts[3] === '') {
            throw HttpException::badRequest('Invalid composite cursor.');
        }
        [,,$value,$id] = $parts;
        // The inclusive bound lets engines start an index range at the sort value.
        return $query->where($column, $op . '=', $value)->where(static fn(QueryBuilder $q): QueryBuilder =>
            $q->where($column, $op, $value)->orWhere(static fn(QueryBuilder $tie): QueryBuilder =>
                $tie->where($column, $value)->where($key, $op, $id)));
    }

    /** Inspect or compile the exact page query, including any extra row. */
    public function pageQuery(): QueryBuilder
    {
        $params = $this->parameters();
        return $this->pageStatement($this->filtered(), $params['page'], $params['size']);
    }

    private function pageStatement(QueryBuilder $query, int $page, int $size): QueryBuilder
    {
        $cursor = isset($this->features['cursorPagination']);
        $extra = $this->extraParameters();
        $reverse = isset($extra['before']);
        $token = $extra['before'] ?? $extra['after'] ?? '';
        if ($reverse && isset($extra['after'])) {
            throw HttpException::badRequest('Send only one cursor.');
        }
        $ordered = $this->ordered($query, $reverse);
        if ($cursor && $token !== '') {
            $ordered = $this->seek($ordered, $token, $reverse);
        }
        if (!$cursor) {
            $ordered = $ordered->offset(($page - 1) * $size);
        }
        $probe = $cursor || isset($this->features['totalMode']) || $this->countCache;
        return $ordered->limit($size + (int) $probe);
    }

    /** @return array{rows:list<array<string,mixed>>,hasMore?:bool,previousCursor?:string,nextCursor?:string} */
    private function pageRows(QueryBuilder $query, int $page, int $size): array
    {
        $cursor = isset($this->features['cursorPagination']);
        $reverse = isset($this->extraParameters()['before']);
        $token = $cursor ? $this->parameter($reverse ? 'before' : 'after') : '';
        $statement = $this->pageStatement($query, $page, $size);
        $start = \hrtime(true);
        $items = $statement->get();
        $this->diagnostics?->record($statement, 'page', $start);
        $more = \count($items) > $size;
        $items = \array_slice($items, 0, $size);
        if ($reverse) {
            $items = \array_reverse($items);
        }
        $result = ['rows' => $this->enrich($items)];
        if ($cursor && $items) {
            $first = $this->cursorToken($items[0]);
            $last = $this->cursorToken($items[\count($items) - 1]);
            if ($reverse ? $more : $token !== '') {
                $result['previousCursor'] = $first;
            }
            if (!$reverse ? $more : $token !== '') {
                $result['nextCursor'] = $last;
            }
        }
        if (!$cursor && $statement->state()->limit > $size) {
            $result['hasMore'] = $more;
        }
        return $result;
    }

    private function jumpForm(int $page, int $last): string
    {
        $html = '<form method="get" data-page-jump action="' . self::e($this->endpoint ?? $this->path()) . '">';
        $params = $this->parameters() + $this->extraParameters();
        unset($params['page']);
        foreach ($params as $key => $value) {
            if (\is_array($value)) {
                foreach ($value as $field => $item) {
                    $html .= '<input type="hidden" name="' . self::e($key . '[' . $field . ']') . '" value="' . self::e($item) . '">';
                }
            } elseif ($value !== '') {
                $html .= '<input type="hidden" name="' . $key . '" value="' . self::e((string) $value) . '">';
            }
        }
        return $html . '<input aria-label="' . $this->caption('Page') . '" name="page" type="number" min="1" max="' . $last . '" required value="' . $page . '"><button type="submit">' . $this->caption('Go') . '</button></form>';
    }
}
