<?php

declare(strict_types=1);

/** Optional page and policy features compile away for existing inline screens. */
final class ScreenOptions
{
    public static function pages(array $screen, array $permissions, array $fields): array
    {
        if (empty($screen['pages'])) {
            return [];
        }
        $pages = [];
        foreach (['list' => 'get', 'create' => 'post', 'detail' => 'get', 'edit' => 'put', 'dashboard' => 'get'] as $mode => $verb) {
            if (!isset($permissions[$verb]) && !($mode === 'edit' && isset($permissions['delete']))) {
                continue;
            }
            if ($mode === 'dashboard' && !isset($screen['pages'][$mode])) {
                continue;
            }
            $config = $screen['pages'][$mode] ?? [];
            $title = trim($config['title'] ?? '') ?: ucfirst($mode);
            $view = $config['view'] ?? '';
            if (strlen($title) > 120) {
                throw new InvalidArgumentException('Use a page title up to 120 bytes.');
            }
            $pages[$mode] = compact('title', 'view');
            if (strlen($config['role'] ?? '')) {
                new \App\Engine\Auth\Role($config['role']);
                $pages[$mode]['role'] = $config['role'];
            }
            $order = $config['order'] ?? [];
            if ($order) {
                if (!array_is_list($order) || array_diff($order, array_keys($fields)) || count(array_unique($order)) !== count($order)) {
                    throw new InvalidArgumentException("Choose each field once for the $mode page.");
                }
                $pages[$mode]['order'] = $order;
            }
        }
        return $pages;
    }

    public static function templates(array $pages, bool $twig): array
    {
        if (!$pages) {
            return [];
        }
        $ext = $twig ? '.twig.stub' : '.stub';
        $body = strtr(file_get_contents(__DIR__ . '/pages' . $ext), [
            '@CREATE_LINK@' => isset($pages['create']) ? ' · <a href="?screen=create">Create</a>' : '',
            '@EDIT_LINK@' => !isset($pages['edit']) ? '' : ($twig
                ? '<a href="?screen=edit&amp;id={{ entry.id }}">Edit #{{ entry.id }}</a>'
                : '<a href="?screen=edit&amp;id=<?= (int) $entry[\'id\'] ?>">Edit #<?= (int) $entry[\'id\'] ?></a>'),
            '@TABLE@' => file_get_contents(__DIR__ . '/grid' . $ext),
        ]);
        $gated = array_column($pages, 'role');
        foreach (['list','detail','create','edit','dashboard'] as $key) {
            $guard = $gated && isset($pages[$key]['role']);
            $body = str_replace(["@OPEN_$key@", "@END_$key@"], [
                !$guard ? '' : ($twig ? "{% if navigation.$key is defined %}" : "<?php if (isset(\$navigation['$key'])): ?>"),
                !$guard ? '' : ($twig ? '{% endif %}' : '<?php endif ?>'),
            ], $body);
        }
        $body = strtr($body, [
            '@DASH_LINK@' => isset($pages['dashboard']) ? ' · <a href="?screen=dashboard">Dashboard</a>' : '',
            '@DASH_BODY@' => isset($pages['dashboard']) ? file_get_contents(__DIR__ . '/dashboard-view' . $ext) : '',
        ]);
        $filter = '<input type="hidden" name="screen" value="dashboard">';
        return [
            '@DASH_FILTER@' => !isset($pages['dashboard']) ? '' : ($twig
                ? "{% if pageMode == 'dashboard' %}$filter{% endif %}\n"
                : "<?php if (\$pageMode === 'dashboard'): ?>$filter<?php endif ?>\n"),
            '@RECORDS@' => $twig ? "(pageMode == 'create' ? [{}] : (pageMode == 'edit' ? rows : []))"
                : "(\$pageMode === 'create' ? [[]] : (\$pageMode === 'edit' ? \$rows : []))",
            '@GRID@' => $body,
        ];
    }

    public static function policy(array $fields, array $rules): array
    {
        $roles = $validation = false;
        foreach ($fields as $name => $definition) {
            [$type, $nullable, , , $settings] = $definition;
            if (!empty($settings['writeRole'])) {
                new \App\Engine\Auth\Role($settings['writeRole']);
                if (!$nullable || !($settings['editable'] ?? true) || !empty($settings['required']) || isset($settings['relation'])) {
                    throw new InvalidArgumentException("Restrict editing only on optional, editable fields without relationships: $name.");
                }
                $roles = true;
            }
            if (!empty($settings['checks'])) {
                if (!$nullable || !array_is_list($settings['checks']) || count($settings['checks']) > 7
                    || !in_array($settings['combine'] ?? 'all', ['all','any'], true)
                    || !empty($settings['condition']) || !empty($settings['writeRole']) || !($settings['editable'] ?? true)
                    || in_array($settings['widget'] ?? '', ['file','image'], true)) {
                    throw new InvalidArgumentException("Use up to seven conditions on an optional editable field: $name.");
                }
                foreach ($settings['checks'] as $check) {
                    $source = $check['when'] ?? '';
                    $op = $check['comparison'] ?? 'is';
                    if ($source === $name || !isset($fields[$source]) || !is_string($check['equals'] ?? null)
                        || !in_array($op, ['is','is not','above','below'],true)
                        || (in_array($op,['above','below'],true) && (!is_numeric($check['equals'])
                            || !in_array($fields[$source][0], ['integer','decimal','bigInteger'],true)))) {
                        throw new InvalidArgumentException("Check required conditions on $name.");
                    }
                }
                $validation = true;
            }
            if (!empty($settings['requiredWhen'])) {
                [$depends, $expected] = explode('=', $settings['requiredWhen'], 2) + [1 => ''];
                if (!isset($fields[$depends]) || $name === $depends || $expected === '' || !empty($settings['condition'])
                    || !empty($settings['writeRole']) || in_array($settings['widget'] ?? '', ['file','image'], true)) {
                    throw new InvalidArgumentException("Choose another field and a value for conditional validation on $name.");
                }
                $validation = true;
            }
            if (!empty($settings['errorText'])) {
                if (strlen($settings['errorText']) > 200) {
                    throw new InvalidArgumentException('Use an error message up to 200 bytes.');
                }
                $validation = true;
            }
        }
        $actions = false;
        foreach ($rules['actions'] as $action) {
            if (!empty($action['role'])) {
                new \App\Engine\Auth\Role($action['role']);
                $actions = true;
            }
        }
        return [$roles, $actions, $validation];
    }
}
