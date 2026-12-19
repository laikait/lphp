<?php

declare(strict_types=1);

use App\Engine\Http\Client\Client;
use App\Engine\Module\ModulePath;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

final class ProjectStudio
{
    private const FIXED = ['module.identity.json','module.qualified'];

    /** Build each dependency from the prior member's actual qualified ID and table. */
    public static function application(array $input): array
    {
        $group = $input['group'];
        $members = $input['members'];
        if (!ModulePath::valid($group) || !array_is_list($members) || !$members || count($members) > 10) {
            throw new InvalidArgumentException('Choose a group and one to ten modules.');
        }
        $plans = $seen = $links = [];
        foreach ($members as $member) {
            $name = $member['name'];
            if (!ModulePath::valid($name) || str_contains($name, '/') || isset($seen[strtolower($name)])) {
                throw new InvalidArgumentException('Choose unique module names.');
            }
            $dependency = $member['requires'] ?? '';
            $parent = $plans[$dependency] ?? null;
            if ($dependency !== '' && !$parent) {
                throw new InvalidArgumentException('Choose an earlier module for this dependency.');
            }
            $seen[strtolower($name)] = true;
            $module = "$group/$name";
            $table = strtolower(ModulePath::id($module, true));
            $fields = $member['fields'];
            if (!empty($member['link'])) {
                if (!$parent) {
                    throw new InvalidArgumentException("Choose an earlier module to link to $name.");
                }
                $link = $member['link'];
                $source = array_column($parent['fields'], null, 'name')[$link['display']] ?? null;
                $position = array_search($link['field'], array_column($fields, 'name'), true);
                if ($position === false || ($fields[$position]['type'] ?? '') !== 'string'
                    || !$source || empty($source['list'] ?? true) || !in_array($source['type'], ['string','integer','decimal'], true)) {
                    throw new InvalidArgumentException("Check the relationship field and display column for $name.");
                }
                $column = $link['column'];
                if (!preg_match('/^[a-z][a-z0-9_]{0,59}_id$/D', $column) || in_array($column, array_column($fields, 'name'), true)) {
                    throw new InvalidArgumentException('Choose an unused relationship column ending in _id.');
                }
                $fields[$position] = [
                    'name' => $column, 'label' => $fields[$position]['label'] ?? $dependency,
                    'type' => 'bigInteger', 'widget' => 'relation', 'index' => 'index',
                    'required' => true, 'nullable' => false, 'list' => true, 'editable' => true,
                    'references' => $parent['table'],
                    'relation' => ['id' => ModulePath::id($parent['module'], true), 'table' => $parent['table'],
                        'split' => true, 'soft' => false, 'display' => $source['name']],
                ];
            }
            $reports = !empty($input['reports']);
            $plans[$name] = compact('module', 'table', 'fields') + [
                'action' => 'generate', 'kind' => 'module', 'qualified' => true,
                'parts' => ['database','templates','http','model'], 'test' => true,
                'engine' => $input['engine'], 'crud' => true, 'split' => true,
                'screen' => ['title' => $name, 'rules' => $member['rules'] ?? [], 'reports' => $reports, 'grid' => $reports],
                'requires' => $parent ? ModulePath::id($parent['module'], true) . ' *' : '',
            ];
            if (!empty($input['roles'])) {
                $plans[$name] += ['role' => "$table.editor", 'readerRole' => "$table.reader"];
            }
            $links[$name] = '/' . str_replace('_', '-', $table);
        }
        if (!empty($input['overviewRole'])) {
            if (isset($seen['overview'])) {
                throw new InvalidArgumentException('Reserve Overview for navigation or clear the overview role.');
            }
            $plans['Overview'] = ['action' => 'generate', 'kind' => 'module', 'qualified' => true,
                'module' => "$group/Overview", 'portal' => ['role' => $input['overviewRole'],
                    'title' => basename($group), 'path' => '/' . strtolower(str_replace('/', '-', $group)) . '/overview',
                    'links' => $links, 'forms' => [], 'widgets' => []]];
        }
        return $plans;
    }

    /** Compile the same migration plan as the builder into a disposable connection. */
    public static function sandbox(array $input): array
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            throw new RuntimeException('Enable PDO SQLite for database simulation.');
        }
        $spec = $input['spec'];
        $plans = self::application($spec);
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA foreign_keys = ON');
        $db->beginTransaction();
        $tables = [];
        foreach ($spec['members'] as $member) {
            $name = $member['name'];
            $plan = $plans[$name];
            $fields = $plan['fields'];
            $rows = $input['rows'][$name] ?? [];
            if (!is_array($rows) || !array_is_list($rows) || count($rows) > 250 || !$fields || count($fields) > 100) {
                throw new InvalidArgumentException('Use 1–100 fields and up to 250 test records per module.');
            }
            $migration = Schema::simulate(['driver'=>'sqlite','fields'=>$fields,'table'=>$plan['table']]);
            $columns = ['id', ...array_column($fields, 'name')];
            $placeholders = implode(',', array_fill(0, count($columns), '?'));
            $names = '"' . implode('","', $columns) . '"';
            $table = $plan['table'];
            try {
                foreach ($migration['up'] as $sql) $db->prepare($sql)->execute();
                $insert = $db->prepare("INSERT INTO \"$table\" ($names) VALUES ($placeholders)");
                foreach ($rows as $i=>$row) {
                    if (!is_int($row['id'] ?? null) || $row['id'] <= 0) throw new InvalidArgumentException('Expected a positive test record ID.');
                    $values = [$row['id']];
                    foreach ($fields as $field) {
                        $key = $field['name'];
                        if (isset($member['link']['column']) && $key === $member['link']['column']) $key = $member['link']['field'];
                        $value = $row[$key] ?? $field['default'] ?? null;
                        if ($value === '') $value = null;
                        if ($value !== null && !is_scalar($value)) throw new InvalidArgumentException("Invalid test value in $name.$key.");
                        if ($value !== null && in_array($field['type'], ['integer','bigInteger'], true) && filter_var($value, FILTER_VALIDATE_INT) === false) {
                            throw new InvalidArgumentException("Use a whole number for $name.$key.");
                        }
                        if ($value !== null && $field['type'] === 'decimal' && !is_numeric($value)) throw new InvalidArgumentException("Use a number for $name.$key.");
                        $values[] = is_bool($value) ? (int)$value : $value;
                    }
                    $insert->execute($values);
                }
                $tables[] = ['module'=>$name,'table'=>$table,'rows'=>(int)$db->query("SELECT COUNT(*) FROM \"$table\"")->fetchColumn(),
                    'relationships'=>count($db->query("PRAGMA foreign_key_list(\"$table\")")->fetchAll())];
            } catch (PDOException $error) {
                throw new InvalidArgumentException("Check $name fields, required values, unique keys and linked records. " . $error->getMessage());
            }
        }
        $db->rollBack();
        return compact('tables');
    }

    public static function snapshots(string $root, array $input, array $paths): array
    {
        $owner = $input['module'];
        $changes = new Changes($root, $owner);
        $scope = ['scope' => 'source-history.' . $owner];
        if ($input['action'] === 'snapshot' && !isset($input['label'])) {
            if (isset($input['inspect'])) {
                $version = Workspace::drafts($root, $scope + ['id'=>$input['inspect']]);
                return ['files'=>array_keys($version['data']['files'])];
            }
            return Workspace::drafts($root, $scope);
        }
        $files = [];
        foreach ($paths as $file) {
            if (!in_array(basename($file), self::FIXED, true) && !str_contains('/' . $file, '/Database/Migrations/')) {
                $files[$file] = $changes->read($file);
            }
        }
        if ($input['action'] === 'snapshot') {
            if (isset($input['label'])) {
                if (!$files) {
                    throw new RuntimeException('No editable files to capture.');
                }
                $scope += ['label' => $input['label'],'data' => ['files' => $files]];
            }
            return Workspace::drafts($root, $scope);
        }
        $saved = Workspace::drafts($root, $scope + ['id' => $input['id']])['data']['files'] ?? throw new RuntimeException('Missing source snapshot.');
        $roots = static function ($files) {
            $roots = array_values(array_filter(array_keys($files), static fn($path) => basename($path) === 'module.php'));
            sort($roots);
            return $roots;
        };
        if ($roots($files) !== $roots($saved)) {
            throw new RuntimeException('Module membership changed. Restore the same group before comparing source.');
        }
        if (isset($input['selectedFiles'])) {
            $selected = $input['selectedFiles'];
            if (!$selected || array_diff($selected, array_keys($saved)) || !empty($input['removeExtra'])) {
                throw new InvalidArgumentException('Choose saved files only for a partial restore.');
            }
            // A compiled view and its visual blueprint describe one revision.
            foreach ($selected as $path) {
                $base = preg_replace('/\.(?:php|twig|studio\.json)$/D', '', $path);
                if ($path !== $base && isset($saved["$base.studio.json"])) {
                    foreach (['php','twig','studio.json'] as $suffix) {
                        if (isset($saved["$base.$suffix"])) $selected[] = "$base.$suffix";
                    }
                }
            }
            $saved = array_intersect_key($saved, array_flip($selected));
        }
        if (!empty($input['removeExtra'])) {
            foreach (array_diff_key($files, $saved) as $file => $body) {
                $saved[$file] = null;
            }
        }
        return $changes->apply(array_intersect_key($input, ['apply' => true]), $saved, array_keys($saved), '');
    }

    public static function pdf(array $input, ViewLibrary $library): array
    {
        if (!class_exists(Dompdf\Dompdf::class)) {
            throw new RuntimeException('Install the project PDF dependency first.');
        }
        $sample = $input['sample'];
        $html = ViewDesigner::render($input['design'], $sample, $library);
        $options = new Dompdf\Options();
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setDefaultFont('DejaVu Sans');
        $options->setChroot([dirname((new ReflectionClass(Dompdf\Dompdf::class))->getFileName()) . '/../lib/fonts']);
        $doc = new Dompdf\Dompdf($options);
        $doc->loadHtml('<meta charset="UTF-8"><style>section{display:block!important}tr{page-break-inside:avoid}</style>' . $html, 'UTF-8');
        $doc->setPaper('A4');
        $doc->render();
        return ['pdf' => base64_encode($doc->output())];
    }

    public static function sources(array $input): array
    {
        $sources = json_decode(getenv('STUDIO_REST_SOURCES') ?: '{}', true, 4, JSON_THROW_ON_ERROR);
        if (!isset($input['source'])) {
            return ['names' => array_keys($sources)];
        }
        $url = $sources[$input['source']] ?? '';
        if (!str_starts_with($url, 'https://') || !filter_var($url, FILTER_VALIDATE_URL) || parse_url($url, PHP_URL_USER) !== null) {
            throw new InvalidArgumentException('Configure a named HTTPS JSON endpoint.');
        }
        $response = (new Client(timeout: 8, publicOnly: true, followRedirects: false))->accept('application/json')->get($url);
        if (!$response->successful() || strlen($response->body()) > 500000) {
            throw new RuntimeException('Expected successful JSON up to 500 KB.');
        }
        return ['sample' => json_decode($response->body(), true, 32, JSON_THROW_ON_ERROR)];
    }

    public static function infer(string $source): array
    {
        $nodes = (new ParserFactory())->createForHostVersion()->parse($source);
        $finder = new NodeFinder();
        $types = ['string' => 'Short text','int' => 'Whole number','float' => 'Amount','bool' => 'Switch','DateTime' => 'Date and time','DateTimeImmutable' => 'Date and time'];
        $items = [];
        foreach ($finder->findInstanceOf($nodes, Node\Stmt\Class_::class) as $class) {
            $fields = [];
            foreach ($class->getProperties() as $property) {
                if (!$property->isPublic() || $property->isStatic()) {
                    continue;
                }
                foreach ($property->props as $p) {
                    $fields[$p->name->toString()] = $property->type;
                }
            }
            foreach ($class->getMethod('__construct')?->params ?? [] as $p) {
                if ($p->flags & Node\Stmt\Class_::MODIFIER_PUBLIC) {
                    $fields[$p->var->name] = $p->type;
                }
            }
            foreach ($fields as $key => $type) {
                if (in_array($key, ['id','created_at','updated_at','deleted_at'], true) || preg_match('/password|secret|token|hash/i', $key)) {
                    continue;
                }
                $optional = $type instanceof Node\NullableType;
                $name = $optional ? $type->type : $type;
                if (!($name instanceof Node\Identifier || $name instanceof Node\Name)) {
                    continue;
                }
                $kind = $types[$name->toString()] ?? null;
                if (!$kind) {
                    continue;
                }
                $items[] = ['label' => ucfirst(str_replace('_', ' ', $key)),'type' => $kind,'required' => !$optional];
            }
            if ($items) {
                return ['title' => $class->name?->toString() ?: 'Records','items' => $items,'type' => 'module'];
            }
        }
        throw new RuntimeException('Choose a model with public typed scalar properties.');
    }

    public static function campaign(array $input, string $ns, ViewLibrary $library): array
    {
        $view = $input['reference'];
        $library->includeView($view, null, []);
        $name = $input['name'];
        if (!preg_match('/^[A-Z][a-zA-Z0-9]{1,60}$/D', $name) || !trim($input['subject']) || preg_match('/[\r\n]/', $input['subject'])) {
            throw new InvalidArgumentException('Use a class name and single line subject.');
        }
        return ["Mail/$name.php" => strtr(file_get_contents(__DIR__ . '/campaign.stub'), [
            '{{ns}}' => $ns,'{{name}}' => $name,'{{view}}' => var_export($view,true),'{{subject}}' => var_export($input['subject'],true),
        ])];
    }
}
