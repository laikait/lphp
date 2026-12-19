<?php

declare(strict_types=1);

use App\Engine\Database\Connection;

final class Explorer
{
    public static function browse(Connection $db, array $input): array
    {
        $driver = $db->driver();
        $tables = [];
        $relations = [];
        if ($driver === 'sqlite') {
            foreach ($db->select("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name") as $row) {
                $name = $row['name'];
                $tables[$name] = [];
                foreach ($db->select('SELECT * FROM pragma_table_info(?)', [$name]) as $col) {
                    $tables[$name][] = self::column($col['name'], $col['type'], !$col['notnull'] && !$col['pk'], $col['dflt_value'], (bool) $col['pk']);
                }
                foreach ($db->select('SELECT * FROM pragma_foreign_key_list(?)', [$name]) as $key) {
                    $relations[] = ['from' => "$name." . $key['from'], 'to' => $key['table'] . '.' . $key['to']];
                }
            }
        } else {
            $schema = match ($driver) {
                'mysql' => 'DATABASE()', 'pgsql' => 'current_schema()', 'sqlsrv' => 'SCHEMA_NAME()',
                default => throw new RuntimeException('Unsupported database driver.'),
            };
            $extras = $driver==='mysql' ? ', column_type, column_comment, extra, column_key' : '';
            foreach ($db->select("SELECT table_name, column_name, data_type, is_nullable, column_default, character_maximum_length, numeric_precision, numeric_scale$extras FROM information_schema.columns WHERE table_schema = $schema ORDER BY table_name, ordinal_position") as $col) {
                $col = array_change_key_case($col);
                $tables[$col['table_name']][] = self::column(
                    $col['column_name'],
                    $col['data_type'],
                    $col['is_nullable'] === 'YES',
                    $col['column_default'],
                    null,
                    $col['character_maximum_length'] ?: $col['numeric_precision'],
                    $col['numeric_scale'],
                );
                if ($driver==='mysql' && $col['column_default']===null && $col['column_comment']==='' && $col['extra']===''
                    && $col['column_key']==='' && preg_match('/^(?:smallint|int)(?:\(\d+\))?$/D',$col['column_type'])) {
                    $tables[$col['table_name']][array_key_last($tables[$col['table_name']])]['plainInteger'] = true;
                }
                if ($driver === 'pgsql' && $col['data_type'] === 'character varying' && $col['character_maximum_length'] === null) {
                    $list = &$tables[$col['table_name']];
                    $list[array_key_last($list)]['unbounded'] = true;
                    unset($list);
                }
            }
            $keys = $driver === 'mysql'
                ? 'SELECT table_name, column_name, referenced_table_name, referenced_column_name FROM information_schema.key_column_usage WHERE table_schema = DATABASE() AND referenced_table_name IS NOT NULL'
                : "SELECT k.table_name, k.column_name, p.table_name AS referenced_table_name, p.column_name AS referenced_column_name FROM information_schema.referential_constraints r JOIN information_schema.key_column_usage k ON k.constraint_schema=r.constraint_schema AND k.constraint_name=r.constraint_name JOIN information_schema.key_column_usage p ON p.constraint_schema=r.unique_constraint_schema AND p.constraint_name=r.unique_constraint_name AND p.ordinal_position=k.ordinal_position WHERE k.table_schema=$schema";
            foreach ($db->select($keys) as $key) {
                $key = array_change_key_case($key);
                $relations[] = ['from' => $key['table_name'] . '.' . $key['column_name'], 'to' => $key['referenced_table_name'] . '.' . $key['referenced_column_name']];
            }
        }
        $rows = [];
        $table = $input['table'] ?? '';
        if ($table !== '') {
            if (!isset($tables[$table]) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $table)) {
                throw new InvalidArgumentException('Select an existing table.');
            }
            $names = array_column($tables[$table], 'name');
            $safe = array_values(array_filter($names, static fn($name) => preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $name)
                && !preg_match('/password|secret|token|credential|salt|hash|payload|private|key|session|binary/i', $name)));
            if ($safe && !preg_match('/session|token|credential|secret|password|cache|queue/i', $table)) {
                $rows = $db->table($table)->select(...$safe)->orderBy($safe[0])->offset(max(0, (int) ($input['page'] ?? 0)) * 25)->limit(25)->get();
                foreach ($rows as &$row) {
                    foreach ($row as &$value) {
                        if (is_string($value)) {
                            $value = mb_substr($value, 0, 500);
                        }
                    }
                }
            }
        }
        return compact('driver', 'tables', 'relations', 'rows');
    }

    private static function column(string $name, string $sql, bool $nullable, mixed $default, ?bool $primary, mixed $size = null, mixed $scale = null): array
    {
        preg_match('/\((\d+)(?:,\s*(\d+))?\)/', $sql, $digits);
        $type = match (true) {
            preg_match('/bigint/i', $sql) === 1 => 'bigInteger',
            preg_match('/bool|tinyint/i', $sql) === 1 => 'boolean',
            preg_match('/int/i', $sql) === 1 => 'integer',
            preg_match('/numeric|decimal|real|float|double/i', $sql) === 1 => 'decimal',
            preg_match('/datetime|timestamp/i', $sql) === 1 => 'dateTime',
            strtolower($sql) === 'date' => 'date',
            preg_match('/text/i', $sql) === 1 => 'text',
            default => 'string',
        };
        $size = $size ?: ($digits[1] ?? ($type === 'decimal' ? 12 : 255));
        $scale = $scale ?? $digits[2] ?? 2;
        return compact('name', 'sql', 'type', 'nullable', 'size', 'scale', 'default', 'primary');
    }
}
