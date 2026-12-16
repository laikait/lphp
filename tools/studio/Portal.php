<?php

declare(strict_types=1);

final class Portal
{
    use PortalLogic;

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
            if (!in_array($widget['kind'], ['KPI','Bars','Table'], true) || !is_string($widget['title'])) {
                throw new InvalidArgumentException('Choose a saved table, bar chart or KPI.');
            }
            if (!empty($widget['view'])) {
                $library->includeView($widget['view'], null, []);
            }
            $query = $compile($widget['plan']);
            $keys = array_map(static fn($key) => str_replace('.', '_', $key), $query['labels']);
            if (count(array_unique($keys)) !== count($keys) || count($widget['steps']) > 24) {
                throw new InvalidArgumentException('Use unique field aliases and at most 24 steps.');
            }
            foreach ($widget['steps'] as $step) {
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
        return $result;
    }
}
