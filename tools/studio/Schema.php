<?php

declare(strict_types=1);

use App\Engine\Database\Structure\Table;
use App\Engine\Developer\ModuleScaffold;

final class Schema
{
    private static function identifier(string $name): string
    {
        if (!preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $name)) {
            throw new InvalidArgumentException('Use lowercase database names such as order_items (63 characters maximum).');
        }
        return $name;
    }

    private static function alteration(array $input, string $stamp, string $name, string $operation): array
    {
        $column = self::identifier($input['column']);
        $original = new Table($name, true);
        $undo = new Table($name, true);
        if ($operation === 'rename') {
            $target = self::identifier($input['target']);
            if ($target === $column) {
                throw new InvalidArgumentException('Choose a different column name.');
            }
            $original->renameColumn($column, $target);
            $undo->renameColumn($target, $column);
            $up = "renameColumn('$column', '$target')";
            $down = "renameColumn('$target', '$column')";
        } elseif ($operation === 'drop') {
            if (($input['confirmDrop'] ?? '') !== "$name.$column") {
                throw new InvalidArgumentException("Confirm the permanent data loss by typing $name.$column.");
            }
            $original->dropColumn($column);
            $up = "dropColumn('$column')";
            $down = null;
        } elseif (in_array($operation, ['index','unique','dropIndex','dropUnique'], true)) {
            $columns = [$column];
            if (!empty($input['additional'])) {
                foreach (explode(',', $input['additional']) as $extra) {
                    $columns[] = self::identifier(trim($extra));
                }
            }
            if (count(array_unique($columns)) !== count($columns)) {
                throw new InvalidArgumentException('Each indexed column must appear once.');
            }
            $inverse = ['index' => 'dropIndex', 'unique' => 'dropUnique', 'dropIndex' => 'index', 'dropUnique' => 'unique'][$operation];
            $original->$operation(...$columns);
            $undo->$inverse(...$columns);
            $args = "('" . implode("', '", $columns) . "')";
            $up = $operation . $args;
            $down = $inverse . $args;
        } else {
            throw new InvalidArgumentException('Choose a supported schema operation.');
        }
        $original->check();
        if ($down !== null) {
            $undo->check();
        }
        $block = static fn(string $call): string =>
            "\$tables->alter('$name', static function (Table \$table): void {\n            \$table->$call;\n        });";
        $path = "Database/Migrations/{$stamp}_" . strtolower($operation) . "_{$name}_{$column}.php";
        $stub = $down === null ? 'forward.stub' : 'migration.stub';
        return [$path => strtr(file_get_contents(__DIR__ . '/' . $stub), [
            '{{up}}' => $block($up), '{{down}}' => $down === null ? '' : $block($down),
        ])];
    }

    public static function migration(array $input, string $stamp): array
    {
        $name = self::identifier($input['table']);
        $alter = !empty($input['alter']);
        if ($alter && ($input['operation'] ?? 'add') !== 'add') {
            return self::alteration($input, $stamp, $name, $input['operation']);
        }
        $table = new Table($name, $alter);
        $up = $down = [];
        if (!$alter) {
            $table->id();
            $up[] = '$table->id();';
        }
        foreach ($input['fields'] as $field) {
            $column = self::identifier($field['name']);
            $type = $field['type'];
            $args = match ($type) {
                'string' => [(int) $field['size']],
                'decimal' => [(int) $field['size'], (int) $field['scale']],
                'integer', 'bigInteger', 'text', 'boolean', 'date', 'dateTime' => [],
                default => throw new InvalidArgumentException('Unknown column type.'),
            };
            if ($column === 'id' || ($alter && empty($field['nullable']) && ($field['default'] ?? '') === '')) {
                throw new InvalidArgumentException('The id is automatic. Add nullable columns to existing tables.');
            }
            $definition = $table->$type($column, ...$args);
            $code = "\$table->$type('$column'" . ($args ? ', ' . implode(', ', $args) : '') . ')';
            if (!empty($field['nullable'])) {
                $definition->nullable();
                $code .= '->nullable()';
            }
            if (($field['default'] ?? '') !== '') {
                $default = $field['default'];
                if (in_array($type, ['integer', 'bigInteger', 'boolean'], true)) {
                    $default = filter_var($default, FILTER_VALIDATE_INT);
                    if ($default === false || ($type === 'boolean' && !in_array($default, [0, 1], true))) {
                        throw new InvalidArgumentException("Invalid default for $column.");
                    }
                    if ($type === 'boolean') {
                        $default = (bool) $default;
                    }
                }
                if ($type === 'decimal' && !is_numeric($default)) {
                    throw new InvalidArgumentException('Enter a decimal default.');
                }
                $definition->default($default);
                $code .= '->default(' . var_export($default, true) . ')';
            }
            $index = $field['index'] ?? '';
            if ($index !== '') {
                if (!in_array($index, ['unique', 'index'], true)) {
                    throw new InvalidArgumentException('Invalid index type.');
                }
                $definition->$index();
                $code .= "->$index()";
                $down[] = '$table->drop' . ucfirst($index) . "('$column');";
            }
            $up[] = "$code;";
            if (!empty($field['references'])) {
                if ($alter || $type !== 'bigInteger') {
                    throw new InvalidArgumentException('References require a bigInteger on a new table.');
                }
                $target = self::identifier($field['references']);
                $table->foreign($column)->references($target);
                $up[] = "\$table->foreign('$column')->references('$target');";
            }
            $down[] = "\$table->dropColumn('$column');";
        }
        if (!$alter && !empty($input['timestamps'])) {
            $table->timestamps();
            $up[] = '$table->timestamps();';
        }
        if (!$alter && !empty($input['soft'])) {
            $table->dateTime('deleted_at')->nullable();
            $up[] = "\$table->dateTime('deleted_at')->nullable();";
        }
        if (!$alter && !empty($input['composite'])) {
            $columns = array_map('trim', explode(',', $input['composite']));
            $method = !empty($input['unique']) ? 'unique' : 'index';
            foreach ($columns as $column) {
                self::identifier($column);
            }
            $table->$method(...$columns);
            $up[] = '$table->' . $method . "('" . implode("', '", $columns) . "');";
        }
        $table->check();
        $operation = $alter ? 'alter' : 'create';
        $block = static fn(string $method, array $lines): string =>
            "\$tables->$method('$name', static function (Table \$table): void {\n            "
            . implode("\n            ", $lines) . "\n        });";
        $path = "Database/Migrations/{$stamp}_{$operation}_{$name}.php";
        return [$path => strtr(file_get_contents(__DIR__ . '/migration.stub'), [
            '{{up}}' => $block($operation, $up),
            '{{down}}' => $alter ? $block('alter', $down) : "\$tables->drop('$name');",
        ])];
    }

    public static function crud(array $input, string $stamp, string $namespace): array
    {
        if (!$input['fields'] || !empty($input['alter'])) {
            throw new InvalidArgumentException('CRUD needs a new table with at least one field.');
        }
        $files = self::migration($input, $stamp);
        if (!empty($input['existing'])) {
            $files = [];
        }
        if (!empty($input['pivot'])) {
            $target = self::identifier($input['pivot']);
            $source = $input['table'];
            if ($source === $target) {
                throw new InvalidArgumentException('Choose a different related table.');
            }
            $files += self::migration(['table' => $source . '_' . $target, 'fields' => [
                ['name' => $source . '_id', 'type' => 'bigInteger', 'references' => $source],
                ['name' => $target . '_id', 'type' => 'bigInteger', 'references' => $target],
            ], 'composite' => $source . '_id,' . $target . '_id', 'unique' => true], $stamp);
        }
        $id = $input['moduleId'];
        $parts = array_values(array_diff($input['parts'], ['database', 'seeder', 'http', 'templates']));
        $files += ModuleScaffold::files($id, $namespace, $parts, $stamp);
        $table = $input['table'];
        \App\Engine\Auth\Capability::of($table . '.manage');
        $fields = $properties = $sample = [];
        $custom = [];
        foreach ($input['fields'] as $field) {
            $settings = array_intersect_key($field, array_flip(['widget','choices','label','list','search','filter','editable','references','section','condition','default','minimum','maximum','format','required']));
            $format = $settings['format'] ?? '';
            if (!in_array($format, ['', 'email', 'url', 'alpha', 'slug'], true)
                || ($format !== '' && !in_array($field['type'], ['string','text'], true))) {
                throw new InvalidArgumentException('Format rules require a string or text column.');
            }
            $numeric = in_array($field['type'], ['integer','bigInteger','decimal'], true);
            foreach (['minimum','maximum'] as $bound) {
                $limit = $settings[$bound] ?? '';
                if ($limit === '') {
                    continue;
                }
                if ($numeric ? !is_numeric($limit) : (!in_array($field['type'], ['string','text'], true)
                    || !ctype_digit((string) $limit) || ($field['type'] === 'string' && $limit > $field['size']))) {
                    throw new InvalidArgumentException("Invalid $bound for " . $field['name']);
                }
            }
            if (($settings['minimum'] ?? '') !== '' && ($settings['maximum'] ?? '') !== ''
                && $settings['minimum'] > $settings['maximum']) {
                throw new InvalidArgumentException('Minimum must be at most maximum.');
            }
            if (($settings['editable'] ?? true) === false && empty($field['nullable']) && ($field['default'] ?? '') === '') {
                throw new InvalidArgumentException('Read-only fields must be nullable or have a default.');
            }
            if (!empty($settings['condition']) && (empty($field['nullable']) || !preg_match('/^[a-z][a-z0-9_]*=.+$/D', $settings['condition'])
                || !in_array(explode('=', $settings['condition'], 2)[0], array_column($input['fields'], 'name'), true))) {
                throw new InvalidArgumentException('Conditional fields need Null and an existing field=value condition.');
            }
            if (!empty($settings['search']) && !in_array($field['type'], ['string','text'], true)) {
                throw new InvalidArgumentException('Search requires string or text fields.');
            }
            if (in_array($settings['widget'] ?? '', ['select','radio'], true) && empty($settings['choices'])) {
                throw new InvalidArgumentException('Add choices for select and radio fields.');
            }
            $name = $field['name'];
            $phpType = match ($field['type']) {
                'integer', 'bigInteger' => 'int', 'boolean' => 'bool', default => 'string',
            };
            $properties[] = "        private ?$phpType \$$name = null,";
            if (($settings['widget'] ?? '') === 'custom') {
                $custom["Templates/Fields/$name.php"] = file_get_contents(__DIR__ . '/custom.stub');
            }
            $sample[$name] = match (true) {
                !empty($field['nullable']) => null,
                ($field['default'] ?? '') !== '' => $field['default'],
                !empty($field['choices']) => trim(explode(',', $field['choices'])[0]),
                default => match ($field['type']) {
                    'integer', 'bigInteger', 'boolean' => 1,
                    'date' => '2026-01-01', 'dateTime' => '2026-01-01 00:00:00',
                    'decimal' => '0', 'string' => substr("Example $name", 0, (int) $field['size']),
                    default => "Example $name",
                },
            };
            $fields[$field['name']] = [$field['type'], !empty($field['nullable']), (int) ($field['size'] ?? 0), (int) ($field['scale'] ?? 0), $settings];
        }
        $slug = $input['slug'] ?? '';
        if ($slug === '') {
            $slug = str_replace('_', '-', $table);
        }
        if (!preg_match('~^[a-z][a-z0-9_/-]*$~D', $slug)) {
            throw new InvalidArgumentException('Use a route prefix such as api/products.');
        }
        $permissions = [];
        foreach (['get' => 'view', 'post' => 'create', 'put' => 'update', 'delete' => 'delete'] as $method => $action) {
            $permissions[$method] = $table . '.' . (!empty($input['split']) ? $action : 'manage');
        }
        $role = '';
        if (!empty($input['role'])) {
            $grant = new \App\Engine\Auth\Role($input['role'], array_values(array_unique($permissions)));
            $role = "        \$access->role('$grant->name', " . var_export($grant->capabilities, true) . ");\n";
        }
        $layout = $input['layout'] ?? 'sections';
        if (!in_array($layout, ['sections','tabs','steps'], true)) {
            throw new InvalidArgumentException('Unknown layout.');
        }
        $tokens = [
            '{{layout}}' => $layout, '{{role}}' => $role, '{{permissions}}' => var_export($permissions, true),
            '{{properties}}' => implode("\n", $properties), '{{sample}}' => var_export($sample, true),
            '{{soft}}' => !empty($input['soft']) ? 'true' : 'false',
            '{{timestamps}}' => !empty($input['timestamps']) ? 'true' : 'false',
            '{{api}}' => !empty($input['apiOnly']) ? 'true' : 'false',
            '{{ns}}' => $namespace, '{{id}}' => $id, '{{table}}' => $table,
            '{{slug}}' => $slug, '{{fields}}' => var_export($fields, true),
        ];
        if (in_array('model', $parts, true)) {
            $class = $input['modelClass'] ?? $id;
            if (!ModuleScaffold::validName('model', $class)) {
                throw new InvalidArgumentException('Invalid model class.');
            }
            unset($files["Model/$id.php"]);
            $files["Model/$class.php"] = strtr(file_get_contents(__DIR__ . '/model.stub'), ['{{id}}' => $class] + $tokens);
        }
        $entry = $files['module.php'];
        $files['module.php'] = substr($entry, 0, strrpos($entry, '};'))
            . strtr(file_get_contents(__DIR__ . '/routes.stub'), $tokens);
        $files['Http/Records.php'] = strtr(file_get_contents(__DIR__ . '/records.stub'), $tokens);
        if (empty($input['apiOnly'])) {
            $files += $custom;
            $files['Templates/navigation.php'] = strtr(file_get_contents(__DIR__ . '/navigation.stub'), $tokens);
            $files['assets/js/records.js'] = file_get_contents(__DIR__ . '/controls.stub');
            $files['Templates/index.php'] = strtr(file_get_contents(__DIR__ . '/form.stub'), $tokens);
        }
        if (in_array('seeder', $input['parts'], true)) {
            [$file, $body] = ModuleScaffold::starter('seeder', $table, $id, $namespace);
            if (!empty($input['sample'])) {
                foreach ($input['fields'] as $field) {
                    if (!empty($field['references']) && empty($field['nullable'])) {
                        throw new InvalidArgumentException('Provide required relationship IDs in a custom seeder.');
                    }
                }
                $body = strtr(file_get_contents(__DIR__ . '/seed.stub'), $tokens);
            }
            $files[$file] = $body;
        }
        return $files;
    }

    public static function blueprint(array $input, array $files): string
    {
        $data = array_intersect_key($input, array_flip(['module','moduleId','modelClass','table','fields','timestamps','parts','crud','apiOnly','slug','existing','soft','pivot','composite','unique','test','split','role','sample','layout','version','description','requires']));
        $data['format'] = 2;
        $data['generated'] = array_map(
            static fn($body) => hash('sha256', $body),
            array_intersect_key($files, array_flip(['Http/Records.php','Templates/index.php','module.php','Model/' . ($input['modelClass'] ?? $input['moduleId']) . '.php'])),
        );
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }

    public static function regenerate(array $input, string $stamp, string $ns, Changes $changes): array
    {
        $old = json_decode($changes->read('builder.json') ?? '{}', true, 32, JSON_THROW_ON_ERROR);
        if (($old['format'] ?? null) !== 2 || $old['module'] !== $input['module'] || !is_array($old['generated'] ?? null)) {
            throw new RuntimeException('Regeneration needs a Studio 2 blueprint. Import older blueprints as a new module.');
        }
        $old['moduleId'] = $input['moduleId'];
        $before = array_column($old['fields'], null, 'name');
        $after = array_column($input['fields'], null, 'name');
        foreach ($before as $name => $field) {
            foreach (['type','nullable','size','scale','default','index','references'] as $key) {
                if (!isset($after[$name]) || (string) ($after[$name][$key] ?? '') !== (string) ($field[$key] ?? '')) {
                    throw new RuntimeException("Schema conflict on $name. Use a separate migration for removals, renames or type changes.");
                }
            }
        }
        $next = $old;
        $next['fields'] = $input['fields'];
        $previous = self::crud($old, $stamp, $ns);
        $fresh = self::crud($next, $stamp, $ns);
        $files = [];
        $added = array_diff_key($after, $before);
        if ($added) {
            $files = self::migration(['alter' => true, 'table' => $old['table'], 'fields' => array_values($added)], $stamp);
        }
        $path = 'Http/Records.php';
        $actual = $changes->read($path) ?? throw new RuntimeException('Missing generated handler.');
        if ($actual !== $previous[$path]) {
            foreach ($after as $field) {
                $rules = array_intersect_key($field, array_flip(['minimum','maximum','format','required']));
                if (array_filter($rules, static fn($v) => $v !== '' && $v !== false)
                    && !str_contains($actual, "\$settings['minimum']")) {
                    throw new RuntimeException('This handler predates validation rules. Update Http/Records.php before adding rules.');
                }
            }
            $fresh[$path] = Source::updateFields($actual, $previous[$path], $fresh[$path]);
        }
        $files[$path] = $fresh[$path];
        $model = 'Model/' . ($old['modelClass'] ?? $input['moduleId']) . '.php';
        if (isset($fresh[$model]) && $fresh[$model] !== $previous[$model]) {
            $text = $changes->read($model) ?? throw new RuntimeException('Missing model.');
            $files[$model] = Source::updateConstructor($text, $previous[$model], $fresh[$model]);
        }
        foreach ($fresh as $target => $body) {
            if (str_starts_with($target, 'Templates/Fields/') && $changes->read($target) === null) {
                $files[$target] = $body;
            }
        }
        $nextData = json_decode(self::blueprint($next, $fresh), true, 32, JSON_THROW_ON_ERROR);
        $nextData['generated'] = array_replace($old['generated'], [$path => hash('sha256', $fresh[$path])]);
        if (isset($files[$model])) {
            $nextData['generated'][$model] = hash('sha256', $files[$model]);
        }
        $files['builder.json'] = json_encode($nextData, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        return $files;
    }
}
