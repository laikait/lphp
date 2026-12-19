<?php

declare(strict_types=1);

final class Workspace
{
    public static function defaults(string $root, array $input = []): array
    {
        $scope = ['scope' => 'project.defaults'];
        $items = self::drafts($root, $scope)['items'];
        $revision = $items[0]['id'] ?? '';
        if (!isset($input['data'])) {
            return $revision === '' ? [] : ['revision' => $revision] + self::drafts($root, $scope + ['id' => $revision])['data'];
        }
        $data = array_intersect_key($input['data'], array_flip(['group','folder','layout','size','accent']));
        if ($revision !== $input['base']) {
            throw new RuntimeException('Project defaults changed. Refresh before saving.');
        }
        if (($data['group'] !== '' && !preg_match('~^[A-Z][a-zA-Z0-9_]*(?:/[A-Z][a-zA-Z0-9_]*)*$~D', $data['group']))
            || !in_array($data['layout'], ['sections','tabs','steps'], true) || !in_array($data['size'], [10,25,50,100], true)
            || !preg_match('/^#[a-fA-F0-9]{6}$/D', $data['accent'])) {
            throw new InvalidArgumentException('Check the project defaults and use a group such as Billing/Sales.');
        }
        if ($data['folder'] !== '') {
            ViewLibrary::name($data['folder']);
        }
        self::drafts($root, $scope + ['label' => 'Project settings','data' => $data]);
        return self::defaults($root);
    }

    public static function drafts(string $root, array $input): array
    {
        $key = hash('sha256', $input['scope']);
        $path = $root;
        if (!isset($input['data']) && !is_dir("$root/system/Backups/studio-drafts/$key")) {
            return ['items' => []];
        }
        foreach (['system','Backups','studio-drafts',$key] as $segment) {
            $path .= "/$segment";
            if (is_link($path) || (!is_dir($path) && !mkdir($path, 0700))) {
                throw new RuntimeException('Choose a writable local draft folder.');
            }
        }
        if (isset($input['data'])) {
            $label = trim($input['label']);
            $body = json_encode(['version' => 1,'label' => $label,'data' => $input['data']], JSON_THROW_ON_ERROR);
            if (!$label || strlen($label) > 100 || !is_array($input['data']) || strlen($body) > 500000) {
                throw new InvalidArgumentException('Name the draft and keep it under 500 KB.');
            }
            $id = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Ymd-His-u') . '-' . bin2hex(random_bytes(6));
            if (file_put_contents("$path/$id.tmp", $body, LOCK_EX) !== strlen($body) || !rename("$path/$id.tmp", "$path/$id.json")) {
                throw new RuntimeException('Could not save the shared draft.');
            }
        }
        $items = [];
        foreach (array_slice(array_reverse(glob("$path/*.json") ?: []), 0, 50) as $file) {
            if (realpath($file) !== $file || filesize($file) > 500000) {
                continue;
            }
            $entry = json_decode(file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
            $id = basename($file, '.json');
            if (($input['id'] ?? '') === $id) {
                return $entry;
            }
            $items[] = ['id' => $id,'label' => $entry['label']];
        }
        if (isset($input['id'])) {
            throw new RuntimeException('Refresh shared drafts.');
        }
        return compact('items');
    }

    public static function restore(Changes $changes, array $input): array
    {
        $file = $input['file'];
        $revision = $input['revision'];
        if (in_array($file, ['module.identity.json','module.qualified','builder.json'], true)
            || str_starts_with($file, 'Database/Migrations/')) {
            throw new RuntimeException('Use a complete change restore for identity, blueprint and migration files.');
        }
        $path = preg_replace('/\.(studio\.json|php|twig)$/D', '', $file);
        $meta = "$path.studio.json";
        if ($path !== $file && ($changes->read($meta) !== null || str_ends_with($file, '.studio.json'))) {
            $raw = $changes->history($meta, $revision)['content'];
            $layout = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            $ext = ViewDesigner::engine($layout['engine'] ?? 'php');
            $source = $changes->history("$path.$ext", $revision)['content'];
            if (hash('sha256', $source) !== $layout['hash']) {
                throw new RuntimeException('This version has customized source. Restore the full change.');
            }
            foreach (['php','twig','html.twig','phtml'] as $other) {
                if ($other !== $ext && $changes->read("$path.$other") !== null) {
                    throw new RuntimeException('Restore the engine conversion as a complete change.');
                }
            }
            return [$meta => $raw,"$path.$ext" => $source];
        }
        return [$file => $changes->history($file, $revision)['content']];
    }

    public static function version(Changes $changes, array $input): array
    {
        $file = $input['file'];
        if (!isset($input['revision'])) {
            return $changes->history($file);
        }
        if ($input['revision'] === 'current') {
            return ['content' => $changes->read($file)];
        }
        return $changes->history($file,$input['revision']);
    }
}
