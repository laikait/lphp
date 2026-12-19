<?php

declare(strict_types=1);

use App\Engine\Config\DotEnv;

require_once __DIR__ . '/SettingsHistory.php';

/** Files are selected by the caller's allowlist. Never follow directory or file links. */
final class LocalSettings
{
    public static function directory(string $dir, bool $create = false): bool
    {
        if (is_link($dir)) {
            throw new RuntimeException('Use a local settings directory.');
        }
        if (!is_dir($dir)) {
            if (!$create) {
                return false;
            }
            if (!mkdir($dir, 0700)) {
                throw new RuntimeException('Cannot create settings directory.');
            }
        }
        if (realpath($dir) !== $dir) {
            throw new RuntimeException('Use a local settings directory.');
        }
        return true;
    }

    public static function read(string $path): ?string
    {
        if (is_link($path)) {
            throw new RuntimeException('Choose a local settings file.');
        }
        if (!file_exists($path)) {
            return null;
        }
        if (!is_file($path) || realpath($path) !== $path) {
            throw new RuntimeException('Choose a local settings file.');
        }
        $source = file_get_contents($path, false, null, 0, 500001);
        if ($source === false || strlen($source) > 500000) {
            throw new RuntimeException('Choose a readable file up to 500 KB.');
        }
        return $source;
    }

    public static function save(string $root, string $path, ?string $source, string $next, string $suffix, bool $private = false, string $operation = 'environment'): array
    {
        return SettingsHistory::commit($root, [compact('path','source','next','suffix','private')], $operation);
    }

    public static function environment(string $root, array $input): array
    {
        $files = ['.env','.env.example'];
        foreach (glob("$root/.env.*") ?: [] as $path) {
            if (preg_match('/^\.env\.[a-zA-Z0-9_-]{1,40}$/D', basename($path)) && !is_link($path) && is_file($path)) {
                $files[] = basename($path);
            }
        }
        $files = array_values(array_unique($files));
        $file = $input['file'] ?? '.env';
        $other = $input['other'] ?? '.env.example';
        if (!in_array($file, $files, true) || !in_array($other, $files, true)) {
            throw new RuntimeException('Choose a listed environment.');
        }
        $path = "$root/$file";
        $source = self::read($path);
        $values = DotEnv::parse($source ?? '');
        $reference = DotEnv::parse(self::read("$root/$other") ?? '');
        $revision = hash('sha256', serialize($source));
        if (!isset($input['operation'])) {
            $rows = [];
            foreach (array_keys($values + $reference) as $name) {
                $status = !isset($values[$name]) ? 'Missing' : (!isset($reference[$name]) ? 'Only here' : ($values[$name] === $reference[$name] ? 'Same' : 'Different'));
                $rows[] = ['name' => $name,'status' => $status,'present' => isset($values[$name]),'empty' => ($values[$name] ?? null) === ''];
            }
            return compact('files', 'rows', 'revision');
        }
        $name = $input['name'];
        if ($file === '.env.example' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,119}$/D', $name) || !in_array($input['operation'], ['set','remove'], true)) {
            throw new RuntimeException('Choose an editable environment and a variable name.');
        }
        if ($revision !== $input['revision']) {
            throw new RuntimeException('Environment changed. Reload first.');
        }
        $remove = $input['operation'] === 'remove';
        $value = $remove ? '' : $input['value'];
        if (strlen($value) > 4096 || preg_match('/[\r\n\x00]/', $value)) {
            throw new RuntimeException('Use a single-line value up to 4096 bytes.');
        }
        $line = $name . '="' . strtr($value, ['\\' => '\\\\','"' => '\\"']) . '"';
        $eol = str_contains($source ?? '', "\r\n") ? "\r\n" : "\n";
        $lines = preg_split('/\r\n|\r|\n/', $source ?? '');
        $found = false;
        foreach ($lines as $i => $old) {
            if (!preg_match('/^\s*(?:export +)?' . $name . '\s*=/D', $old)) {
                continue;
            }
            if ($found) {
                throw new RuntimeException('Resolve duplicate variables first.');
            }
            $found = true;
            if ($remove) {
                unset($lines[$i]);
            } else {
                $lines[$i] = $line;
            }
        }
        if (!$found) {
            if ($remove) {
                throw new RuntimeException('Choose an existing variable.');
            }
            if (end($lines) === '') {
                array_pop($lines);
            }
            $lines[] = $line;
            $lines[] = '';
        }
        $next = implode($eol, $lines);
        if ($remove) {
            unset($values[$name]);
        } else {
            $values[$name] = $value;
        }
        if (strlen($next) > 500000 || DotEnv::parse($next) !== $values) {
            throw new RuntimeException('Could not preserve the environment.');
        }
        $apply = hash('sha256', serialize([$file,$revision,$next]));
        if (!isset($input['apply'])) {
            return compact('apply');
        }
        if (!hash_equals($apply, $input['apply'])) {
            throw new RuntimeException('Review the environment change again.');
        }
        return self::save($root,$path,$source,$next,$file,true);
    }
}
