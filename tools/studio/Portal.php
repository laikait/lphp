<?php

declare(strict_types=1);

final class Portal
{
    use PortalLogic;
    // Read only literal PAGE data. Never load a generated handler in Studio.
    public static function open(Changes $changes, string $id, string $ns): array
    {
        $source = $changes->read('Http/Portal.php') ?? throw new RuntimeException('No application handler.');
        $tree = (new PhpParser\ParserFactory())->createForHostVersion()->parse($source);
        $node = (new PhpParser\NodeFinder())->findFirst($tree, static fn($n) =>
            $n instanceof PhpParser\Node\Const_ && $n->name->toString() === 'PAGE');
        if (!$node) {
            throw new RuntimeException('Expected a Studio application page.');
        }
        $config = (new PhpParser\ConstExprEvaluator())->evaluateSilently($node->value);
        if (!isset($config['path'],$config['widgets'],$config['forms'])) {
            throw new RuntimeException('Missing page configuration.');
        }
        $meta = json_decode($changes->read('portal.json') ?? '{}', true, 16, JSON_THROW_ON_ERROR);
        $actual = $custom = [];
        foreach (['Http/Portal.php','Templates/index.php','module.php','Http/PortalLogic.php'] as $file) {
            $text = $changes->read($file) ?? throw new RuntimeException("Missing $file.");
            $actual[$file] = hash('sha256', $text);
            if (isset($meta['generated'])) {
                $matches = ($meta['generated'][$file] ?? '') === $actual[$file];
            } else {
                // Original beta pages predate portal.json. Match their normalized generator stubs.
                $normalized = match ($file) {
                    'Http/Portal.php' => str_replace(
                        ["namespace $ns\\Http;", "@$id/index"],
                        ['namespace {{ns}}\\Http;', '@{{id}}/index'],
                        substr_replace($text, '{{config}}', $node->value->getStartFilePos(), $node->value->getEndFilePos() - $node->value->getStartFilePos() + 1),
                    ),
                    'Templates/index.php' => str_replace($config['path'] . '/account', '{{path}}/account', $text),
                    'module.php' => str_replace(
                        ["use $ns\\Http\\Portal;", "'$id'", "'$id.", "'" . $config['path'] . "'","'" . $config['path'] . "/account'"],
                        ['use {{ns}}\\Http\\Portal;',"'{{id}}'","'{{id}}.","'{{path}}'","'{{path}}/account'"],
                        $text,
                    ),
                    default => str_replace("namespace $ns\\Http;\n\n", '', $text),
                };
                $matches = hash('sha256', $normalized) === [
                    'Http/Portal.php' => 'a55f69530b91e2b1c59eeee98e93b4c5234981d2b936118c5730927b200ed6c1',
                    'Templates/index.php' => '1cee7d26b7de192e973de875f145bfbadf23f863dc2841e7491a5e52b66368b8',
                    'module.php' => '1a2f263c7fa9ffeb501e97f19aa6e497bcfd4c26735d72a4093d832dcb46c709',
                    'Http/PortalLogic.php' => '204466bde3ed132544e78abbafd8c9d9e5e02a9e6d0bdf15062a8e08ec3e00b2',
                ][$file];
            }
            if (!$matches) {
                $custom[] = $file;
            }
        }
        foreach ($config['widgets'] as &$widget) {
            unset($widget['query']);
        }
        return ['portal' => $config,'custom' => $custom,'revision' => hash('sha256', serialize([$actual,$meta]))];
    }


    /** Render Studio's own view stub without executing the project's template files. */
    public static function preview(array $config, array $results, ViewLibrary $library, array $sample, bool $account, bool $guest): string
    {
        $title = $config['title'];
        $forms = $config['forms'];
        $links = $config['links'];
        $base = $token = '';
        $displayName = (string) ($sample['name'] ?? 'Sample user');
        $filterValue = (string) ($sample['filter'] ?? '');
        $detailId = (string) ($sample['detail'] ?? '');
        $hasFilter = (bool) array_filter($config['widgets'], static fn($widget) => !empty($widget['filter']));
        $pageNumber = 1;
        $cards = [];
        foreach ($results as $i => $rows) {
            $widget = $config['widgets'][$i];
            $limit = (int) ($widget['plan']['limit'] ?? 25);
            $html = empty($widget['view']) ? '' : $library->includeView($widget['view'], [
                'rows'=>$rows, 'record'=>$rows[0] ?? [], 'count'=>count($rows),
            ], []);
            $cards[] = compact('rows','limit','html') + $widget;
        }
        $e = static fn(string $value) => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        ob_start();
        try {
            require __DIR__ . '/portal-view.stub';
            return str_replace('{{path}}', $e($config['path']), ob_get_contents());
        } finally {
            ob_end_clean();
        }
    }

    public static function plan(array $data, string $ns, ViewLibrary $library, callable $compile): array
    {
        $id = $data['moduleId'];
        $config = $data['portal'];
        $path = $config['path'];
        $role = $config['role'];
        $widgets = $config['widgets'];
        if (!preg_match('~^/[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*$~D', $path)
            || !preg_match(\App\Engine\Auth\Role::PATTERN, $role) || count($widgets) > 12) {
            throw new InvalidArgumentException('Choose a local page path, a role and up to twelve widgets.');
        }
        if (!is_string($config['title']) || trim($config['title']) === '' || strlen($config['title']) > 160) {
            throw new InvalidArgumentException('Enter a page title up to 160 bytes.');
        }
        foreach ($config['forms'] as $form => $target) {
            if (!in_array($form, ['Login','Register','Recovery','Profile','Logout'], true)
                || !preg_match('~^/[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*$~D', $target)) {
                throw new InvalidArgumentException('Choose local POST paths for account forms.');
            }
        }
        foreach ($config['links'] as $label => $url) {
            if (!$label || !preg_match('~^/[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*$~D', $url)) {
                throw new InvalidArgumentException('Use a label and a local navigation path.');
            }
        }
        foreach ($widgets as $i => $widget) {
            if (!in_array($widget['kind'], ['KPI','Bars','Table','Line'], true) || !is_string($widget['title'])) {
                throw new InvalidArgumentException('Choose a saved table, chart or KPI.');
            }
            if (!empty($widget['view'])) {
                $library->includeView($widget['view'], null, []);
            }
            $plan = $widget['plan'];
            $dynamic = [];
            foreach (['owner','tenant','filter','detail'] as $scope) {
                $key = $widget[$scope] ?? '';
                if ($key === '') {
                    continue;
                }
                if (!str_starts_with($key, $plan['table'] . '.')) {
                    throw new InvalidArgumentException('Choose a base table column.');
                }
                $dynamic[count($plan['filters'] ?? [])] = $scope;
                $plan['filters'][] = ['column' => $key,'op' => '=','value' => ''];
            }
            $query = $compile($plan, $dynamic);
            $query['dynamic'] = $dynamic;
            $keys = array_map(static fn($key) => str_replace('.', '_', $key), $query['labels']);
            if (count(array_unique($keys)) !== count($keys) || count($widget['steps']) > 24) {
                throw new InvalidArgumentException('Use unique field aliases and at most 24 steps.');
            }
            foreach ($widget['steps'] as $step) {
                $repeat = $step['repeat'] ?? 1;
                $guard = $step['when'] ?? '';
                if (!is_int($repeat) || $repeat < 1 || $repeat > 36
                    || ($repeat > 1 && !in_array($step['op'], ['+','-','*','/'], true))
                    || ($guard !== '' && (!in_array($guard, $keys, true) || !is_string($step['equals'] ?? null)
                        || in_array($step['op'], ['Keep','Exclude'], true)))) {
                    throw new InvalidArgumentException('Choose an earlier field for conditions and repeat arithmetic 1–36 times.');
                }
                if (!is_string($step['right']) || !is_string($step['yes']) || !is_string($step['no'])
                    || !in_array($step['left'], $keys, true) || !in_array($step['op'], ['+','-','*','/','=','>','<','Keep','Exclude'], true)
                    || (!is_numeric($step['right']) && !in_array($step['right'], $keys, true) && !str_starts_with($step['right'], '"'))
                    || !preg_match('/^[a-z][a-z0-9_]{0,39}$/D', $step['out'])) {
                    throw new InvalidArgumentException('Check step inputs, output variable and operand. Prefix text with a double quote.');
                }
                if (!in_array($step['op'], ['Keep','Exclude'], true)) {
                    $keys[] = $step['out'];
                }
            }
            $widgets[$i]['query'] = $query;
        }
        $config['widgets'] = $widgets;
        $result = ['Http/PortalLogic.php' => str_replace('trait PortalLogic', "namespace $ns\\Http;\n\ntrait PortalLogic", file_get_contents(__DIR__ . '/PortalLogic.php'))];
        foreach (['module.php' => 'portal-routes','Http/Portal.php' => 'portal-handler','Templates/index.php' => 'portal-view'] as $file => $stub) {
            $result[$file] = strtr(file_get_contents(__DIR__ . "/$stub.stub"), [
                '{{ns}}' => $ns, '{{id}}' => $id, '{{path}}' => $path, '{{config}}' => var_export($config, true),
            ]);
        }
        $result['portal.json'] = json_encode(['version' => 1,'generated' => array_map(static fn($v) => hash('sha256', $v), $result)], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
        return $result;
    }
}
