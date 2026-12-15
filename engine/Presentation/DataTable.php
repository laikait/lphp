<?php

declare(strict_types=1);

namespace App\Engine\Presentation;

use App\Engine\Database\Query\QueryBuilder;
use App\Engine\Http\Request;
use App\Engine\Model\Model;
use App\Engine\Routing\Router;
use App\Engine\Schema\Schema;
use App\Engine\Security\Csrf;
use App\Engine\Template\TemplateManager;

final class DataTable
{
    public function __construct(
        private readonly ?Request $request = null,
        private readonly ?Csrf $csrf = null,
        private readonly ?TemplateManager $templates = null,
        private readonly ?Router $router = null,
    ) {}

    public function query(QueryBuilder $query, ?Request $request = null): Table
    {
        return new Table($query, $request ?? $this->request, $this->csrf, $this->templates, $this->router);
    }

    /** @param non-empty-list<string> $columns Explicitly choose public fields, key first. */
    public function fromModel(QueryBuilder $query, Model $model, array $columns, ?Request $request = null): Table
    {
        return $this->fromFields($query, $model->attributeNames(), $columns, $request);
    }

    /** @param non-empty-list<string> $columns */
    public function fromSchema(QueryBuilder $query, Schema $schema, array $columns, ?Request $request = null): Table
    {
        return $this->fromFields($query, $schema->fieldNames(), $columns, $request);
    }

    /** @param list<string> $fields
     * @param non-empty-list<string> $columns */
    private function fromFields(QueryBuilder $query, array $fields, array $columns, ?Request $request): Table
    {
        if (\array_diff($columns, $fields)) {
            throw new \InvalidArgumentException('Choose declared fields only.');
        }
        $table = $this->query($query, $request);
        foreach ($columns as $column) {
            $table->column($column);
        }
        return $table;
    }

    /** @param non-empty-list<string> $columns
     * @param list<string> $searchable
     * @param array<string,scalar> $filters
     *
     * @return array{total:int,page:int,perPage:int,rows:list<array<string,mixed>>}
     */
    public function page(
        QueryBuilder $query,
        array $columns,
        array $searchable = [],
        string $search = '',
        array $filters = [],
        ?string $sort = null,
        string $direction = 'asc',
        int $page = 1,
        int $perPage = 25,
    ): array {
        $sort ??= $columns[0];
        if (!\in_array($sort, $columns, true) || !\in_array($direction, ['asc', 'desc'], true) || \array_diff($searchable, $columns) || \array_diff(\array_keys($filters), $columns) || $page < 1 || $page > 10000000 || $perPage < 1 || $perPage > 100) {
            throw new \InvalidArgumentException('Invalid table parameters.');
        }
        $query = self::filtered($query, $searchable, $search, $filters);
        $total = $query->count();
        $query = self::ordered($query, $columns, $sort, $direction);
        $rows = $query->limit($perPage)->offset(($page - 1) * $perPage)->get();

        return \compact('total', 'page', 'perPage', 'rows');
    }

    /**
     * @internal
     *
     * @param list<string> $searchable
     * @param array<string, scalar> $filters
     */
    public static function filtered(QueryBuilder $query, array $searchable, string $search, array $filters): QueryBuilder
    {
        foreach ($filters as $key => $value) {
            $query = $query->where($key, $value);
        }
        if ($search !== '' && $searchable) {
            $query = $query->where(static function (QueryBuilder $q) use ($searchable, $search): QueryBuilder {
                foreach ($searchable as $column) {
                    $q = $q->orWhere($column, 'like', '%' . $search . '%');
                }

                return $q;
            });
        }

        return $query;
    }

    /**
     * @internal
     *
     * @param non-empty-list<string> $columns
     */
    public static function ordered(QueryBuilder $query, array $columns, string $sort, string $direction): QueryBuilder
    {
        $query = $query->select(...$columns)->orderBy($sort, $direction);
        if ($sort !== $columns[0]) {
            $query = $query->orderBy($columns[0]);
        }

        return $query;
    }
}
