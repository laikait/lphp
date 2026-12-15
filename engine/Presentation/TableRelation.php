<?php

declare(strict_types=1);

namespace App\Engine\Presentation;

use App\Engine\Database\Query\QueryBuilder;

/** @internal */
final readonly class TableRelation
{
    public function __construct(private QueryBuilder $query, private string $foreignKey, private string $key, private string $value) {}

    /** @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    public function load(string $name, array $rows): array
    {
        $ids = \array_values(\array_unique(\array_filter(\array_column($rows, $this->foreignKey), 'is_scalar')));
        $lookup = $ids ? \array_column($this->query->select($this->key, $this->value)->whereIn($this->key, $ids)->get(), $this->value, $this->key) : [];
        $result = [];
        foreach ($rows as $row) {
            $row[$name] = isset($row[$this->foreignKey]) ? ($lookup[$row[$this->foreignKey]] ?? null) : null;
            $result[] = $row;
        }
        return $result;
    }
}
