<?php

declare(strict_types=1);

require_once __DIR__ . '/ScreenOptions.php';
require_once __DIR__ . '/Registry.php';
require_once __DIR__ . '/WorkflowEffects.php';
require_once __DIR__ . '/FieldOptions.php';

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

    private static function alteration(array $input, string $stamp, string $name, string $operation, ?array &$plan): array
    {
        $column = self::identifier($input['column']);
        if ($operation === 'widen') {
            $size = (int) ($input['size'] ?? 0);
            $mysql = ($input['driver'] ?? '') === 'mysql';
            if ($mysql && (empty($input['plainInteger']) || !is_bool($input['nullable'] ?? null) || !in_array($input['fromType'],['int','smallint'],true))) {
                throw new InvalidArgumentException('Choose a plain signed MySQL integer without default, comment or index.');
            }
            if ($column === 'id' || (!$mysql && ($input['driver'] ?? '') !== 'pgsql')) {
                throw new InvalidArgumentException('Choose an ordinary PostgreSQL column.');
            }
            [$from,$to] = match ($input['fromType']) {
                'int','integer'=>['integer','bigint'],
                'smallint'=>['smallint','integer'],
                'character varying'=>$size > 0 && $size <= 10485760 ? ["varchar($size)",'text']
                    : throw new InvalidArgumentException('Select a bounded character varying column.'),
                default=>throw new InvalidArgumentException('Select an integer or bounded character varying column.'),
            };
            $call = static function (string $type) use ($name, $column, $mysql, $input, &$plan, $to): string {
                $sql = $mysql
                    ? sprintf('ALTER TABLE `%s` MODIFY COLUMN `%s` %s %s', $name, $column, $type, $input['nullable'] ? 'NULL' : 'NOT NULL')
                    : sprintf('ALTER TABLE "%s" ALTER COLUMN "%s" TYPE %s', $name, $column, $type);
                if ($plan !== null) {
                    $plan[$type === $to ? 'up' : 'down'] = [$sql];
                }
                $driver = $mysql ? 'mysql' : 'pgsql';
                return '$tables->raw(' . var_export($sql, true) . ", '$driver');";
            };
            return ["Database/Migrations/{$stamp}_widen_{$name}_{$column}.php"=>strtr(file_get_contents(__DIR__ . '/migration.stub'), [
                '{{up}}'=>$call($to), '{{down}}'=>$call($from),
            ])];
        }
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
        } elseif ($operation === 'foreign') {
            $target = self::identifier($input['target']);
            $foreign = $original->foreign($column)->references($target)->onDelete($input['onDelete']);
            $undo->dropForeign($column);
            $up = "foreign('$column')->references('$target')->onDelete('{$foreign->deleteAction()}')";
            $down = "dropForeign('$column')";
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
        if ($plan !== null) {
            $plan = ['up' => $original, 'down' => $down === null ? [] : $undo];
        }
        $block = static fn(string $call): string =>
            "\$tables->alter('$name', static function (Table \$table): void {\n            \$table->$call;\n        });";
        $path = "Database/Migrations/{$stamp}_" . strtolower($operation) . "_{$name}_{$column}.php";
        $stub = $down === null ? 'forward.stub' : 'migration.stub';
        return [$path => strtr(file_get_contents(__DIR__ . '/' . $stub), [
            '{{up}}' => $block($up), '{{down}}' => $down === null ? '' : $block($down),
        ])];
    }

    /** Compile a draft without loading a migration file or opening a connection. */
    public static function simulate(array $input): array
    {
        $grammar = match ($input['driver']) {
            'sqlite' => new \App\Engine\Database\SqliteGrammar(),
            'mysql' => new \App\Engine\Database\MySqlGrammar(),
            'pgsql' => new \App\Engine\Database\PostgresGrammar(),
            'sqlsrv' => new \App\Engine\Database\SqlServerGrammar(),
            default => throw new InvalidArgumentException('Select a database dialect.'),
        };
        $plan = [];
        self::migration($input, 'preview', $plan);
        $literal = static fn(string $value) => "'" . str_replace("'", "''", $value) . "'";
        foreach ($plan as $key => $table) {
            if ($table instanceof Table) {
                $plan[$key] = $key === 'up' && empty($input['alter'])
                    ? $grammar->compileCreateTable($table, $literal)
                    : $grammar->compileAlterTable($table, $literal);
            } elseif (is_string($table)) {
                $plan[$key] = [$grammar->compileDropTable($table)];
            }
        }
        return $plan;
    }

    public static function migration(array $input, string $stamp, ?array &$plan = null): array
    {
        $name = self::identifier($input['table']);
        $alter = !empty($input['alter']);
        if ($alter && ($input['operation'] ?? 'add') !== 'add') {
            return self::alteration($input, $stamp, $name, $input['operation'], $plan);
        }
        $table = new Table($name, $alter);
        $rollback = $alter && $plan !== null ? new Table($name, true) : null;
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
                $rollback?->{'drop' . ucfirst($index)}($column);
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
            $rollback?->dropColumn($column);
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
        if ($plan !== null) {
            $rollback?->check();
            $plan = ['up' => $table, 'down' => $rollback ?? $name];
        }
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
        $engine = ViewDesigner::engine($input['engine'] ?? 'php');
        $fields = $properties = $sample = [];
        $custom = [];
        foreach ($input['fields'] as $field) {
            $settings = array_intersect_key($field, array_flip(['rowKeys','dependsOn','choiceParents','writeRole','errorText','requiredWhen','checks','combine','detail','width','badge','widget','choices','relation','label','list','search','filter','editable','references','section','condition','default','minimum','maximum','format','required']));
            if (!in_array($settings['width'] ?? 'Full', ['Full','Half','Third'], true)) {
                throw new InvalidArgumentException('Select a form width.');
            }
            if (isset($settings['relation'])) {
                $settings['relation'] = true;
            }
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
                $custom["Templates/Fields/$name.$engine"] = $engine === 'twig'
                    ? '<input name="{{ name }}" value="{{ value }}" {{ required }}>' . "\n"
                    : file_get_contents(__DIR__ . '/custom.stub');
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
        $methods = $input['methods'] ?? array_keys($permissions);
        if (!is_array($methods) || !in_array('get', $methods, true) || array_diff($methods, array_keys($permissions))) {
            throw new InvalidArgumentException('Choose valid record endpoints including GET.');
        }
        $permissions = array_intersect_key($permissions, array_flip($methods));
        $role = '';
        if (!empty($input['role'])) {
            $grant = new \App\Engine\Auth\Role($input['role'], array_values(array_unique($permissions)));
            $role = "        \$access->role('$grant->name', " . var_export($grant->capabilities, true) . ");\n";
        }
        if (!empty($input['readerRole'])) {
            if (empty($input['split']) || $input['readerRole'] === ($input['role'] ?? '')) {
                throw new InvalidArgumentException('Use a distinct reader role with separate capabilities.');
            }
            $reader = new \App\Engine\Auth\Role($input['readerRole'], [$permissions['get']]);
            $role .= "        \$access->role('$reader->name', " . var_export($reader->capabilities, true) . ");\n";
        }
        $layout = $input['layout'] ?? 'sections';
        if (!in_array($layout, ['sections','tabs','steps'], true)) {
            throw new InvalidArgumentException('Unknown layout.');
        }
        $screen = $input['screen'] ?? [];
        $size = $screen['pageSize'] ?? 25;
        $sort = $screen['sort'] ?? 'id';
        $direction = $screen['direction'] ?? 'asc';
        if (!in_array($size, [10,25,50,100], true) || !in_array($direction, ['asc','desc'], true)
            || ($sort !== 'id' && !isset($fields[$sort]))) {
            throw new InvalidArgumentException('Choose an existing sort field and a supported page size.');
        }
        $order = var_export($sort, true);
        if ($direction === 'desc') {
            $order .= ", 'desc'";
        }
        if ($sort !== 'id') {
            $order .= ")->orderBy('id'";
        }
        $summary = '';
        if (($screen['view'] ?? '') !== '') {
            $reference = var_export($screen['view'], true);
            $summary = "\n" . '<?= $view->render(' . $reference . ', ["rows" => $rows, "record" => $rows[0] ?? [], "count" => count($rows), "page" => $page]) ?>';
        }
        $rules = RecordRules::compile($input);
        if ($rules['actions'] && !isset($permissions['put'])) {
            throw new InvalidArgumentException('Enable PUT to use record actions.');
        }
        $stub = static fn(string $name) => file_get_contents(__DIR__ . "/$name.stub");
        $pages = ScreenOptions::pages($screen, $permissions, $fields);
        [$locked, $actionRoles, $validation] = ScreenOptions::policy($fields, $rules);
        $gated = (bool) array_column($pages, 'role');
        $pageCode = $pages ? str_replace('{{pages}}', var_export($pages, true), $stub('page-mode')) : '';
        $pageData = $pages ? "                'pageMode' => \$pageMode, 'pageTitle' => \$pageTitle, 'pageView' => \$pageView,\n" : '';
        foreach (['page-access' => $gated, 'dashboard' => isset($pages['dashboard'])] as $feature => $enabled) {
            if ($enabled) {
                $pageCode .= $stub($feature);
                $key = $feature === 'dashboard' ? 'stats' : 'navigation';
                $pageData .= "                '$key' => \$$key,\n";
            }
        }
        $ordered = (bool) array_column($pages, 'order');
        $display = $locked ? $stub('field-display') : '';
        if ($ordered) {
            $display .= $locked ? '' : '            $visibleFields = self::FIELDS;' . "\n";
            $display .= '            $visibleFields = array_replace(array_flip($pages[$pageMode][\'order\'] ?? []), $visibleFields);' . "\n";
        }
        $options = FieldOptions::compile($fields);
        $constants = $options ? '    private const OPTIONS = ' . var_export($options, true) . ";\n" : '';
        if ($rules['links'] || $rules['actions'] || $rules['calculations'] || $rules['workflows']) {
            foreach ($rules as $key => $items) {
                $constants .= '    private const ' . strtoupper($key) . ' = ' . var_export($items, true) . ";\n";
            }
        }
        $pivot = $input['pivotLink'] ?? null;
        if ($pivot) {
            if (empty($input['pivot']) || $input['pivot'] !== $pivot['table'] || !isset($permissions['put'])) {
                throw new InvalidArgumentException('Select a related table and enable PUT for link management.');
            }
            self::identifier($pivot['display']);
            $mapping = ['{{join}}' => $table . '_' . $pivot['table'], '{{owner}}' => $table . '_id', '{{other}}' => $pivot['table'] . '_id'];
            $constants .= '    private const PIVOT = ' . var_export($pivot, true) . ";\n";
        }
        $comparison = array_column($rules['workflows'], 'comparison') ? $stub('comparison') : <<<'PHP'
                if ($when === '' || (string) ($data[$when] ?? '') === $rule['equals']) {
PHP;
        if (array_filter(array_column($rules['workflows'], 'checks')) || array_column($rules['workflows'], 'alternative')) {
            $comparison = $stub('conditions');
        }
        $otherwise = array_column($rules['workflows'], 'otherwise') ? <<<'PHP'
 elseif (($rule['otherwise'] ?? '') !== '') {
                    $data[$rule['target']] = $rule['otherwise'];
                }
PHP : '';
        if (array_column($rules['workflows'], 'reject')) {
            $otherwise .= <<<'PHP'
 elseif (($rule['reject'] ?? '') !== '') {
                    return new JsonResponse(['error' => $rule['reject']], 422);
                }
PHP;
        }
        if (array_column($rules['workflows'], 'branches')) {
            $comparison = str_replace('if ($test(', 'if ($matched = $test(', $stub('conditions'));
            $otherwise .= $stub('nested-rules');
        }
        $repeat = $engine === 'twig' && in_array('repeat', array_column($input['fields'], 'widget'), true);
        $effects = WorkflowEffects::tokens($rules['workflows']);
        if (!empty($screen['traceRules']) && $rules['workflows']) {
            $effects['{{effectDeps}}'] .= '        private readonly \App\Engine\Core\Application $workflowApp,' . "\n";
            $effects['{{effectInit}}'] .= '            $workflowMatches = []; $workflowEvent = $id ? "update" : "create";' . "\n";
            $effects['{{effectMatch}}'] .= '                    $workflowMatches[] = $rule["target"];' . "\n";
            $effects['{{effectAfter}}'] = $stub('workflow-history') . $effects['{{effectAfter}}'];
        }
        if (array_filter(array_column($rules['workflows'],'webhook'))) {
            $files['Jobs/StudioWebhook.php'] = str_replace('{{ns}}', $namespace, $stub('webhook'));
        }
        $effects['{{effectAfter}}'] = strtr($effects['{{effectAfter}}'], ['{{table}}'=>$table,'{{ns}}'=>$namespace]);
        $reports = !empty($screen['reports']);
        $tokens = $effects + [
            '{{reports}}'=>$reports ? $stub('reports') : '',
            '{{readSheet}}'=>$reports && isset($permissions['post']) ? $stub('read-sheet') : '',
            '{{loadPivot}}' => $pivot ? strtr($stub('pivot-load'), $mapping) : '',
            '{{changePivot}}' => $pivot ? strtr($stub('pivot-change'), $mapping) : '',
            '{{pivotData}}' => $pivot ? "                'linkOptions' => \$choices, 'linked' => \$linked,\n" : '',
            '{{pages}}' => $pageCode,
            '{{pageData}}' => $pageData,
            '{{fieldDisplay}}' => $display,
            '{{visibleFields}}' => ($locked || $ordered) ? '$visibleFields' : 'self::FIELDS',
            '{{fieldOptions}}' => $options ? $stub('field-options') : '',
            '{{fieldPolicy}}' => $locked ? $stub('field-policy') : '',
            '{{validation}}' => $validation ? $stub('validation') : '',
            '{{error}}' => $validation ? '$message ?: ' : '',
            '{{repeatValues}}' => $repeat ? $stub('repeat-values') : '',
            '{{repeatData}}' => $repeat ? "                'repeatValues' => \$repeatValues,\n" : '',
            '{{constants}}' => $constants,
            '{{formulaScript}}' => $rules['calculations'] ? str_replace('{{id}}', $id, $stub('formula-tag')) : '',
            '{{formulaData}}' => $rules['calculations'] ? ' data-calculations="' . htmlspecialchars(json_encode($rules['calculations'], JSON_THROW_ON_ERROR), ENT_QUOTES, 'UTF-8') . '"' : '',
            '{{resultName}}' => $rules['calculations'] ? ' data-result="<?= $e($name) ?>"' : '',
            '{{auth}}' => ($rules['links'] || $pivot || $locked || $actionRoles || $gated) ? "        private readonly \\App\\Engine\\Auth\\AuthManager \$auth,\n        private readonly \\App\\Engine\\Auth\\Authorizer \$authorizer,\n" : '',
            '{{lookup}}' => $rules['links'] ? $stub('lookup') : '',
            '{{checkLink}}' => $rules['links'] ? $stub('check-link') : '',
            '{{choices}}' => $rules['links'] ? $stub('choices') : '',
            '{{helpers}}' => ($reports && isset($permissions['post']) ? $stub('workbook') : '') . (($rules['links'] || $pivot) ? $stub('related') : '') . ($rules['calculations'] ? $stub('calculation') : ''),
            '{{actions}}' => $rules['actions'] ? "                'recordActions' => " . ($actionRoles
                ? 'array_filter(self::ACTIONS, fn($a) => empty($a["role"]) || $this->auth->identity()->hasRole($a["role"]))'
                : 'self::ACTIONS') . ",\n" : '',
            '{{action}}' => $rules['actions'] ? str_replace('{{timestamps}}', !empty($input['timestamps']) ? 'true' : 'false', str_replace('{{actionRole}}', $actionRoles ? $stub('action-role') : '', $stub('action'))) : '',
            '{{buttons}}' => $rules['actions'] ? $stub('buttons') : '',
            '{{workflow}}' => $rules['workflows'] || $rules['calculations'] ? strtr($stub('workflow'), $effects + ['{{comparison}}' => rtrim($comparison) . "\n", '{{otherwise}}' => $otherwise]) : '',
            '{{screenTitle}}' => htmlspecialchars(($screen['title'] ?? '') ?: $id, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            '{{summary}}' => $summary, '{{pageSize}}' => (string) $size, '{{sort}}' => $order,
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
            if ($rules['calculations']) {
                $files['assets/js/calculations.js'] = file_get_contents(__DIR__ . '/amount.js') . $stub('live-formula');
            }
            $files['assets/css/switch.css'] = file_get_contents(__DIR__ . '/switch.css');
            $files['assets/js/records.js'] = $stub('controls');
            $twig = $engine === 'twig';
            $columns = array_diff(array_column($input['fields'], 'width'), ['Full']);
            $width = $twig ? "{{ settings.width|default('Full') }}" : "<?= \$settings['width'] ?? 'Full' ?>";
            $form = strtr($stub($twig ? 'form.twig' : 'form'), ScreenOptions::templates($pages, $twig) + [
                '@DASH_FILTER@' => '',
                '@PIVOT@' => $pivot ? $stub($twig ? 'pivot.twig' : 'pivot') : '',
                '@OPEN@' => $pages ? 'open' : ($twig ? '{% if not row %}open{% endif %}' : "<?= !\$row ? 'open' : '' ?>"),
                '@post@' => isset($permissions['post']) ? '        <button>Create</button>' . "\n" : '',
                '@put@' => isset($permissions['put']) ? '        <button name="_method" value="PUT">Update</button>' . "\n" : '',
                '@delete@' => isset($permissions['delete']) ? '        <button name="_method" value="DELETE" formnovalidate>Delete</button>' . "\n" : '',
                '@RECORDS@' => $twig ? (isset($permissions['post']) ? '[{}]|merge(rows)' : 'rows')
                    : (isset($permissions['post']) ? 'array_merge([[]], $rows)' : '$rows'),
                '@GRID@' => !empty($screen['grid']) ? $stub($twig ? 'grid.twig' : 'grid') : '',
                '@FIELDSET@' => $columns ? ' class="record-fields"' : '',
                '@WIDTH@' => $columns ? ' class="record-' . $width . '"' : '',
                '@FIELD_CSS@' => $columns ? '<style>' . file_get_contents(__DIR__ . '/record-fields.css') . "</style>\n" : '',
            ]);
            if ($options) {
                $files['assets/js/field-options.js'] = file_get_contents(__DIR__ . '/field-options.js');
                $script = $twig ? "{{ view.asset().module('@ID@', 'js/field-options.js') }}" : "<?= \$e(\$view->asset()->module('{{id}}', 'js/field-options.js')) ?>";
                $encoded = str_replace('{', '&#123;', htmlspecialchars(json_encode($options, JSON_THROW_ON_ERROR), ENT_QUOTES, 'UTF-8'));
                $form = str_replace('<form data-record', '<form data-record data-options="' . $encoded . '"', $form)
                    . '<script type="module" src="' . $script . '"></script>' . "\n";
            }
            if (!empty($screen['tableTools']) || $reports) {
                $toolFile = $reports ? 'reports.js' : 'table-tools.js';
                $files['assets/js/' . $toolFile] = file_get_contents(__DIR__ . '/table-tools.js');
                $tools = str_replace('@METHODS@', implode(',', array_keys($permissions)), $stub($twig ? 'table-tools.twig' : 'table-tools'));
                if ($reports) $tools = str_replace(['table-tools.js','data-table-tools '], ['reports.js','data-table-tools data-reports '], $tools);
                $key = $twig ? '{{ name }}' : '<?= $e($name) ?>';
                $cell = $twig ? "{{ record[name] ?? '' }}" : '<?= $e((string) ($record[$name] ?? \'\')) ?>';
                $form = strtr($form, [
                    '<div style="overflow:auto">' => $tools . '<div style="overflow:auto">',
                    '<th>' => '<th data-key="' . $key . '">',
                    '<td><span' => '<td data-cell="' . $cell . '"><span',
                ]);
                $form = str_replace('<th data-key="' . $key . '">ID</th>', '<th>ID</th>', $form);
            }
            if ($engine === 'twig') {
                $files['Templates/navigation.twig'] = "<a href=\"{{ view.call('route', '$table.get') }}\">$id</a>\n";
                $files['Templates/index.twig'] = strtr($form, [
                    '@ID@' => $id, '@IDREF@' => "@$id", '@LAYOUT@' => $layout, '@SIZE@' => (string) $size,
                    '@TITLE@' => str_replace('{', '&#123;', $tokens['{{screenTitle}}']),
                    '@CALCULATIONS@' => $tokens['{{formulaData}}'] !== '' ? ' data-calculations="' . str_replace('{', '&#123;', htmlspecialchars(json_encode($rules['calculations'], JSON_THROW_ON_ERROR), ENT_QUOTES, 'UTF-8')) . '"' : '',
                    '@SCRIPT@' => $rules['calculations'] ? "<script type=\"module\" src=\"{{ view.asset().module('$id', 'js/calculations.js') }}\"></script>\n" : '',
                    '@SUMMARY@' => $summary === '' ? '' : "{{ view.render($reference, {rows:rows, record:rows[0] ?? {}, count:rows|length, page:page})|raw }}\n",
                ]);
            } else {
                $files['Templates/navigation.php'] = strtr($stub('navigation'), $tokens);
                $files['Templates/index.php'] = strtr($form, $tokens);
            }
            if (!empty($screen['pageLayout'])) {
                $file = "Templates/index.$engine";
                $prefix = $twig ? '' : substr($files[$file], 0, strpos($files[$file], '?>') + 2);
                $body = substr($files[$file], strlen($prefix));
                $files[$file] = $prefix . ViewDesigner::compose($screen['pageLayout'], ['content' => $body], $twig);
            }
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

    public static function managedAsset(string $path): bool
    {
        return in_array($path, ['Jobs/StudioWebhook.php','assets/js/records.js','assets/js/calculations.js','assets/js/table-tools.js','assets/js/reports.js','assets/js/field-options.js','assets/css/switch.css'], true);
    }

    public static function blueprint(array $input, array $files): string
    {
        $data = array_intersect_key($input, array_flip(['pivotLink','methods','readerRole','engine','screen','module','moduleId','modelClass','table','fields','timestamps','parts','crud','apiOnly','slug','existing','soft','pivot','composite','unique','test','split','role','sample','layout','version','description','requires']));
        $data['format'] = 2;
        $data['schemaVersion'] = Registry::VERSION;
        $data['generated'] = array_map(
            static fn($body) => hash('sha256', $body),
            array_filter($files, self::managedAsset(...), ARRAY_FILTER_USE_KEY) + array_intersect_key($files, array_flip(['Http/Records.php','Templates/index.php','Templates/index.twig','module.php','Model/' . ($input['modelClass'] ?? $input['moduleId']) . '.php'])),
        );
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }

    public static function regenerate(array $input, string $stamp, string $ns, Changes $changes): array
    {
        $old = json_decode($changes->read('builder.json') ?? '{}', true, 32, JSON_THROW_ON_ERROR);
        if (($old['format'] ?? null) !== 2 || $old['module'] !== $input['module'] || !is_array($old['generated'] ?? null)) {
            throw new RuntimeException('Regeneration needs a Studio 2 blueprint. Import older blueprints as a new module.');
        }
        Registry::blueprint($old);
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
        if (isset($input['engine'])) {
            $next['engine'] = ViewDesigner::engine($input['engine']);
        }
        $next['fields'] = $input['fields'];
        if (isset($input['screen'])) {
            $next['screen'] = $input['screen'];
            foreach (['methods','readerRole'] as $key) {
                if (isset($input[$key])) {
                    $next[$key] = $input[$key];
                }
            }
            $next['layout'] = $input['layout'] ?? $old['layout'] ?? 'sections';
        }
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
            if (($old['engine'] ?? 'php') !== ($next['engine'] ?? 'php') && $previous[$path] !== $fresh[$path]) {
                throw new RuntimeException('The customized handler cannot be converted automatically.');
            }
            if (RecordRules::compile($old) !== RecordRules::compile($next)) {
                throw new RuntimeException('Cannot change record rules in a customized handler.');
            }
            foreach (['sort' => 'id', 'direction' => 'asc', 'pageSize' => 25] as $key => $default) {
                if (($old['screen'][$key] ?? $default) !== ($next['screen'][$key] ?? $default)) {
                    throw new RuntimeException('Sorting and paging are customized in Http/Records.php. Keep the previous settings.');
                }
            }
            foreach ($after as $field) {
                $rules = array_intersect_key($field, array_flip(['minimum','maximum','format','required']));
                if (array_filter($rules, static fn($v) => $v !== '' && $v !== false)
                    && !str_contains($actual, "\$settings['minimum']")) {
                    throw new RuntimeException('This handler predates validation rules. Update Http/Records.php before adding rules.');
                }
            }
            if (Source::updateFields($previous[$path], $previous[$path], $fresh[$path]) !== $fresh[$path]) {
                throw new RuntimeException('This change needs code outside FIELDS in the customized Http/Records.php handler.');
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
            if (self::managedAsset($target)) {
                $current = $changes->read($target);
                if ($current === null || ($current !== $body && ($old['generated'][$target] ?? null) === hash('sha256', $current))) {
                    $files[$target] = $body;
                }
            }
            if (str_starts_with($target, 'Templates/Fields/') && $changes->read($target) === null) {
                if (str_starts_with($target, 'Templates/Fields/') && $changes->read(substr($target, 0, strrpos($target, '.')) . (str_ends_with($target, '.php') ? '.twig' : '.php')) !== null) {
                    continue;
                }
                $files[$target] = $body;
            }
        }
        $from = $old['engine'] ?? 'php';
        $to = $next['engine'] ?? 'php';
        $nextData = json_decode(self::blueprint($next, $fresh), true, 32, JSON_THROW_ON_ERROR);
        $nextData['generated'] = array_replace($old['generated'], [$path => hash('sha256', $fresh[$path])]);
        foreach ($fresh as $target => $body) {
            if (self::managedAsset($target) && (isset($files[$target]) || $changes->read($target) === $body)) {
                $nextData['generated'][$target] = hash('sha256', $body);
            }
        }
        if ($previous['module.php'] !== $fresh['module.php']) {
            // Keep the manifest, metadata and unrelated registrations as written on disk.
            $registration = static function (string $entry): string {
                $start = strrpos($entry, '$module->access(static function (');
                if ($start === false) {
                    throw new RuntimeException('Missing generated access block.');
                }
                return substr($entry, $start, strrpos($entry, '};') - $start);
            };
            $entry = $changes->read('module.php') ?? throw new RuntimeException('Missing module entry.');
            $beforeRoutes = $registration($previous['module.php']);
            if (substr_count($entry, $beforeRoutes) !== 1) {
                throw new RuntimeException('The access or route block in module.php was customized. Keep the previous endpoints and roles.');
            }
            $files['module.php'] = str_replace($beforeRoutes, $registration($fresh['module.php']), $entry);
            $nextData['generated']['module.php'] = hash('sha256', $files['module.php']);
        }
        foreach (['index', 'navigation'] as $name) {
            $original = "Templates/$name.$from";
            $form = "Templates/$name.$to";
            if (!isset($fresh[$form])) {
                continue;
            }
            $source = $changes->read($original);
            // Refresh older generated forms only when the saved fingerprint still matches.
            $upgrade = $name === 'index' && $source !== null && $source !== $previous[$original]
                && in_array('boolean', array_column($next['fields'], 'type'), true)
                && hash('sha256', $source) === ($old['generated'][$original] ?? null);
            if (!$upgrade && $form === $original && $fresh[$form] === $previous[$original]) {
                continue;
            }
            if (!$upgrade && $source !== $previous[$original]) {
                throw new RuntimeException("$original was customized. Keep the previous screen settings.");
            }
            if ($form !== $original) {
                foreach ([$form, "Templates/$name.html.twig", "Templates/$name.phtml"] as $candidate) {
                    if ($changes->read($candidate) !== null) {
                        throw new RuntimeException("A view already exists at $candidate.");
                    }
                }
                $files[$original] = null;
                unset($nextData['generated'][$original]);
            }
            $files[$form] = $fresh[$form];
            $nextData['generated'][$form] = hash('sha256', $fresh[$form]);
        }
        if (isset($files[$model])) {
            $nextData['generated'][$model] = hash('sha256', $files[$model]);
        }
        $files['builder.json'] = json_encode($nextData, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
        return $files;
    }
}
