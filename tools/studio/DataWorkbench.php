<?php

declare(strict_types=1);

use App\Engine\Database\Connection;

final class DataWorkbench
{
    public static function catalog(array $tables): array
    {
        $available = [];
        foreach ($tables as $name => $columns) {
            if (!preg_match('/^[a-z_][a-z_0-9]*$/iD', $name) || preg_match('/session|token|credential|secret|password|cache|queue/i', $name)) {
                continue;
            }
            foreach ($columns as $c) {
                $key = $c['name'];
                if (preg_match('/^[a-z_][a-z_0-9]*$/iD', $key) && !preg_match('/password|secret|token|credential|salt|hash|payload|private|key|session|binary/i', $key)) {
                    $available[$name][] = $key;
                }
            }
        }
        return $available;
    }

    public static function run(Connection $db, array $plan, bool $compile = false): array
    {
        $schema = Explorer::browse($db, []);
        $tables = self::catalog($schema['tables']);
        $quote = $db->grammar()->identifier(...);
        $base = $plan['table'] ?? '';
        $join = $plan['join'] ?? '';
        if (!isset($tables[$base]) || ($join !== '' && (!isset($tables[$join]) || $join === $base))) {
            throw new InvalidArgumentException('Choose distinct tables in the catalog.');
        }
        $column = static function (string $ref, ?string $owner = null) use ($quote, $tables, $base, $join): string {
            [$name,$key] = array_pad(explode('.', $ref, 2), 2, '');
            if (($owner !== null && $owner !== $name) || !in_array($name, [$base,$join], true) || !in_array($key, $tables[$name] ?? [], true)) {
                throw new InvalidArgumentException("Choose an available column for $ref.");
            }
            return $quote($name) . '.' . $quote($key);
        };
        $from = $quote($base);
        if ($join !== '') {
            $from .= ($plan['leftJoin'] ?? false) ? ' LEFT JOIN ' : ' INNER JOIN ';
            $from .= $quote($join) . ' ON ' . $column($plan['left'], $base) . ' = ' . $column($plan['right'], $join);
        }
        $fields = $plan['columns'] ?? [];
        $agg = $plan['aggregate'] ?? '';
        $calc = $plan['operation'] ?? '';
        if (count($fields) > 16 || !in_array($agg, ['','COUNT','SUM','AVG','MIN','MAX'], true) || !in_array($calc, ['','+','-','*','/'], true)) {
            throw new InvalidArgumentException('Check selected columns, aggregate or calculation.');
        }
        $group = array_map($column, array_unique($fields));
        $select = $group;
        $labels = array_values(array_unique($fields));
        $value = '';
        if ($calc !== '') {
            $rhs = $column($plan['operand']);
            $value = ($calc === '/' ? '(1.0 * ' : '(') . $column($plan['measure']) . " $calc " . ($calc === '/' ? "NULLIF($rhs,0)" : $rhs) . ')';
        }
        if ($agg !== '') {
            if (!$value) {
                $value = $agg === 'COUNT' ? '*' : $column($plan['measure']);
            }
            $value = "$agg($value)";
        }
        if ($value !== '') {
            $select[] = $value;
            $labels[] = $agg ?: 'calculated';
        }
        if (!$select) {
            throw new InvalidArgumentException('Select columns or a calculation.');
        }
        $alias = [];
        foreach (array_values($select) as $i => $expr) {
            $alias[] = $expr . ' AS metric' . $i;
        }
        $sql = 'SELECT ' . implode(', ', $alias) . ' FROM ' . $from;
        $bindings = $clauses = [];
        if (count($plan['filters'] ?? []) > 8) {
            throw new InvalidArgumentException('Use at most eight filters.');
        }
        foreach ($plan['filters'] ?? [] as $filter) {
            if (!in_array($filter['op'], ['=','<>','>','<','>=','<=','LIKE'], true) || !is_scalar($filter['value'])) {
                throw new InvalidArgumentException('Choose a filter operator and simple value.');
            }
            $clauses[] = $column($filter['column']) . ' ' . $filter['op'] . ' ?';
            $bindings[] = $filter['value'];
        }
        if ($clauses) {
            $sql .= ' WHERE ' . implode(' AND ', $clauses);
        }
        if ($agg !== '' && $group) {
            $sql .= ' GROUP BY ' . implode(', ', $group);
        }
        $sql .= ' ORDER BY ' . count($select) . (!empty($plan['descending']) ? ' DESC' : ' ASC') . ' LIMIT ' . min(100, max(1, (int) ($plan['limit'] ?? 25)));
        if ($compile) return compact("sql", "bindings", "labels");
        $rows = [];
        foreach ($db->select($sql, $bindings) as $row) {
            $rows[] = array_combine($labels, array_map(static fn($v) => is_string($v) ? mb_substr($v, 0, 500) : $v, array_values($row)));
        }
        return compact('sql','rows','labels');
    }
}
