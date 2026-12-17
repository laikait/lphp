<?php

declare(strict_types=1);

/** Extensions are versioned project data. They cannot register PHP or scripts. */
final class Registry
{
    public const VERSION = 2;

    public static function blueprint(array $data): array
    {
        $schema = $data['schemaVersion'] ?? 1;
        if (!in_array($schema, [1,self::VERSION], true)) {
            throw new InvalidArgumentException('Update Studio before editing this builder schema.');
        }
        if ($schema === 1 && isset($data['fields'])) {
            foreach ($data['fields'] as &$field) {
                if (($field['widget'] ?? '') === 'switch') {
                    $field['widget'] = 'toggle';
                }
            }
            unset($field);
        }
        $data['schemaVersion'] = self::VERSION;
        return $data;
    }

    public static function catalog(string $root): array
    {
        $entries = $errors = [];
        foreach (array_slice(glob("$root/tools/studio-extensions/*.json") ?: [], 0, 100) as $file) {
            try {
                if (realpath($file) !== $file || filesize($file) > 100000) {
                    throw new RuntimeException('Use a local JSON file up to 100 KB.');
                }
                $entry = self::upgrade(json_decode(file_get_contents($file), true, 24, JSON_THROW_ON_ERROR));
                $id = basename($file, '.json');
                $entries[] = ['id' => $id,'definition' => $entry];
            } catch (Throwable $error) {
                $errors[] = basename($file) . ' · ' . $error->getMessage();
            }
        }
        $catalog = array_column($entries, 'definition', 'id');
        $resolved = [];
        foreach ($entries as $item) {
            $entry = $item['definition'];
            $seen = [];
            while ($entry['type'] === 'theme' && isset($entry['extends'])) {
                $parent = $entry['extends'];
                if (!is_string($parent) || isset($seen[$parent]) || ($catalog[$parent]['type'] ?? '') !== 'theme') {
                    $errors[] = $item['id'] . ' · Missing or circular parent theme.';
                    continue 2;
                }
                $seen[$parent] = true;
                $entry['theme'] += $catalog[$parent]['theme'];
                unset($entry['extends']);
                if (isset($catalog[$parent]['extends'])) {
                    $entry['extends'] = $catalog[$parent]['extends'];
                }
            }
            $resolved[] = ['id' => $item['id'],'definition' => $entry];
        }
        return ['entries' => $resolved,'errors' => $errors,'assistant' => (bool) getenv('STUDIO_ASSISTANT')];
    }

    public static function upgrade(array $entry): array
    {
        if (($entry['version'] ?? null) === 1) {
            $entry = ['version' => 2,'type' => $entry['type'],'title' => $entry['name'],'items' => $entry['items']];
        }
        if (($entry['version'] ?? null) !== 2 || !in_array($entry['type'] ?? '', ['panel','application','module','template','component','theme','answer'], true)
            || !is_string($entry['title'] ?? null) || !trim($entry['title']) || strlen($entry['title']) > 100) {
            throw new InvalidArgumentException('Choose an extension type and a title using schema 2.');
        }
        if ($entry['type'] === 'answer') {
            if (!is_string($entry['text'] ?? null)) {
                throw new InvalidArgumentException('Expected a text answer.');
            }
        } elseif ($entry['type'] === 'panel') {
            $items = $entry['items'] ?? null;
            if (!is_array($items) || !array_is_list($items) || !$items || count($items) > 30) {
                throw new InvalidArgumentException('Use one to thirty panel entries.');
            }
            foreach ($items as $item) {
                if (!in_array($item['type'] ?? '', ['note','check','tool'], true)
                    || !is_string($item['label'] ?? null) || !trim($item['label']) || strlen($item['label']) > 500
                    || ($item['type'] === 'tool' && !is_string($item['target'] ?? null))) {
                    throw new InvalidArgumentException('Use a labeled note, check or Studio tool.');
                }
            }
        } elseif ($entry['type'] === 'application') {
            $items = $entry['items'] ?? null;
            if (!is_array($items) || !array_is_list($items) || !$items || count($items) > 10) {
                throw new InvalidArgumentException('Supply one to ten modules.');
            }
            $seen = [];
            foreach ($items as $item) {
                $name = $item['label'] ?? '';
                $requires = $item['requires'] ?? '';
                if (!is_string($name) || !preg_match('/^[A-Z][A-Za-z0-9]{0,49}$/D', $name)
                    || isset($seen[strtolower($name)]) || !is_string($requires)
                    || ($requires !== '' && ($seen[strtolower($requires)] ?? null) !== $requires)
                    || !in_array($item['type'] ?? '', ['Contacts','Orders','Quotations','Invoices','Payments','Inventory','Support tickets','Appointments'], true)) {
                    throw new InvalidArgumentException('Choose unique PascalCase names, supported screen starters and earlier dependencies.');
                }
                $seen[strtolower($name)] = $name;
            }
        } elseif ($entry['type'] === 'theme') {
            if (!is_array($entry['theme'] ?? null)) {
                throw new InvalidArgumentException('Expected theme settings.');
            }
            DesignStyle::theme(['theme' => $entry['theme'] + ['mode' => 'System']], '<section style="">');
        } else {
            $items = $entry['items'] ?? [];
            if (!$items || !array_is_list($items) || count($items) > 80) {
                throw new InvalidArgumentException('Supply 1 to 80 items.');
            }
            foreach ($items as $item) {
                if (!is_string($item['type'] ?? null) || ($entry['type'] === 'module' && !is_string($item['label'] ?? null))) {
                    throw new InvalidArgumentException('Provide a type for each item and labels for module fields.');
                }
            }
        }
        return $entry;
    }
}
