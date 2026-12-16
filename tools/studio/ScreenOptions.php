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
        foreach (['list' => 'get', 'create' => 'post', 'detail' => 'get', 'edit' => 'put'] as $mode => $verb) {
            if (!isset($permissions[$verb]) && !($mode === 'edit' && isset($permissions['delete']))) {
                continue;
            }
            $config = $screen['pages'][$mode] ?? [];
            $title = trim($config['title'] ?? '') ?: ucfirst($mode);
            $view = $config['view'] ?? '';
            if (strlen($title) > 120) {
                throw new InvalidArgumentException('Use a page title up to 120 bytes.');
            }
            $pages[$mode] = compact('title', 'view');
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
        return [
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
