<?php

declare(strict_types=1);

final class ProjectEdits
{
    public static function edit(array $input, Changes $changes, array $paths): array
    {
        $files = [];
        $move = $input['kind'] === 'moveSources';
        $needle = $move ? $input['from'] : $input['find'];
        if ($needle === '') {
            throw new InvalidArgumentException('Enter a source or search string.');
        }
        $reserved = ['module.php','builder.json','module.qualified','module.identity.json'];
        if (!$move && isset($input['selectedPaths'])) {
            $paths = array_intersect($paths, $input['selectedPaths']);
        }
        foreach ($paths as $file) {
            if (in_array($file, $reserved, true) && ($move || $file !== 'module.php')) {
                continue;
            }
            if (str_starts_with($file, 'Database/Migrations/')) {
                continue;
            }
            if ($move) {
                if ($file !== $needle && !str_starts_with($file, "$needle/")) {
                    continue;
                }
                $target = $input['to'] . substr($file, strlen($needle));
                if (in_array($target, $reserved, true) || str_starts_with($target, 'Database/Migrations/')
                    || pathinfo($file, PATHINFO_EXTENSION) !== pathinfo($target, PATHINFO_EXTENSION)
                    || $changes->read($target) !== null) {
                    throw new RuntimeException("Choose an unused source path with the same extension for $file.");
                }
                $files[$target] = $changes->read($file);
                $files[$file] = null;
            } else {
                $body = $changes->read($file);
                if (str_contains($body, $needle)) {
                    $updated = empty($input['whole']) ? str_replace($needle, $input['replacement'], $body)
                        : preg_replace_callback('~(?<![a-zA-Z0-9_])' . preg_quote($needle, '~') . '(?![a-zA-Z0-9_])~',
                            static fn() => $input['replacement'], $body);
                    if ($updated === null) {
                        throw new RuntimeException('Choose a shorter search term.');
                    }
                    if ($updated !== $body) {
                        $files[$file] = $updated;
                    }
                }
            }
        }
        return $changes->apply(array_intersect_key($input, ['apply' => true]), $files, array_keys($files), '');
    }
}
