<?php

declare(strict_types=1);

/** Every preview binds the selected module, source versions, outputs and deletions. */
final class Changes
{
    public const SOURCE = '~^(?:[A-Z][A-Za-z0-9_]*/)*module\.qualified$|^(?:[a-zA-Z0-9_-]+/)*[a-zA-Z0-9_][\w.-]*\.(?:php|phtml|twig|css|js|json|md|html|txt)$~D';

    public function __construct(private string $root, private string $module) {}

    private function path(string $relative): string
    {
        if (!preg_match(self::SOURCE, $relative)) {
            throw new InvalidArgumentException("Unsupported source path $relative.");
        }
        $path = match ($this->module) {
            ViewLibrary::PROJECT => "$this->root/templates/$relative",
            '@modules' => "$this->root/modules/$relative",
            default => "$this->root/modules/$this->module/$relative",
        };
        for ($p = $path; $p !== $this->root; $p = dirname($p)) {
            if (dirname($p) === $p || is_link($p)) {
                throw new RuntimeException("Cannot follow links for $relative.");
            }
        }
        return $path;
    }

    public function read(string $file): ?string
    {
        $path = $this->path($file);
        if (!file_exists($path)) {
            return null;
        }
        if (!is_file($path) || filesize($path) > 512000 || ($body = file_get_contents($path)) === false || !mb_check_encoding($body, 'UTF-8')) {
            throw new RuntimeException("Cannot read $file as UTF-8 source under 500 KiB.");
        }
        return $body;
    }

    private function backupRoot(): string
    {
        $path = $this->root;
        foreach (['system', 'Backups', 'studio'] as $folder) {
            $path .= '/' . $folder;
            if (is_link($path)) {
                throw new RuntimeException('Linked backup folder.');
            }
        }
        return $path;
    }

    public function moves(): array
    {
        $identity = \App\Engine\Module\ModuleDiscovery::identity("$this->root/modules/$this->module");
        if (!$identity) {
            return [];
        }
        $items = [];
        foreach (array_reverse(glob($this->backupRoot() . '/rename-*/restore.json') ?: []) as $file) {
            if (realpath($file) !== $file) {
                continue;
            }
            $record = json_decode(file_get_contents($file), true);
            if (($record['target'] ?? null) !== 'modules/' . $this->module || ($record['args']['uuid'] ?? null) !== $identity->uuid
                || ($record['args']['new'] ?? null) !== $identity->id || ($record['source'] === $record['target'] && $record['args']['old'] === $identity->id)) {
                continue;
            }
            $items[] = ['backup' => basename(dirname($file)),'from' => substr($record['source'], 8),'id' => $record['args']['old']];
        }
        return $items;
    }

    public function revisions(): array
    {
        $items = [];
        foreach (array_reverse(glob($this->backupRoot() . '/*/changes.json') ?: []) as $file) {
            if ($file !== realpath($file)) {
                continue;
            }
            $record = json_decode(file_get_contents($file), true);
            if (($record['module'] ?? null) !== $this->module) {
                continue;
            }
            $id = basename(dirname($file));
            try {
                $this->rollback($id);
                $reason = '';
            } catch (Throwable $e) {
                $reason = $e->getMessage();
            }
            $items[] = ['revision' => $id,'files' => array_keys($record['after']),'reason' => $reason,
                'creates' => in_array(false, $record['existing'], true)];
            if (count($items) >= 50) {
                break;
            }
        }
        return $items;
    }

    public function history(string $file, ?string $revision = null): array
    {
        $this->path($file);
        $versions = [];
        foreach (array_reverse(glob($this->backupRoot() . '/*', GLOB_ONLYDIR) ?: []) as $dir) {
            $id = basename($dir);
            $path = "$dir/$this->module/$file.bak";
            if (!is_link($dir) && is_file($path) && realpath($path) === $path && filesize($path) <= 512000) {
                if ($revision === $id) {
                    return ['content' => file_get_contents($path)];
                }
                $versions[] = $id;
            }
        }
        if ($revision !== null) {
            throw new RuntimeException('Revision unavailable.');
        }
        return ['versions' => $versions];
    }

    public function rollback(string $id): array
    {
        if (!preg_match('/^\d{8}-\d{6}-[0-9a-f]{10}$/D', $id)) {
            throw new InvalidArgumentException('Invalid change ID.');
        }
        $path = $this->backupRoot() . "/$id/changes.json";
        if (realpath($path) !== $path) {
            throw new RuntimeException('Change record unavailable.');
        }
        $record = json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
        if ($record['module'] !== $this->module) {
            throw new RuntimeException('Select the matching module.');
        }
        $files = [];
        foreach ($record['after'] as $file => $hash) {
            $actual = $this->read($file);
            if (($actual === null ? null : hash('sha256', $actual)) !== $hash) {
                throw new RuntimeException("Cannot undo. $file has changed.");
            }
            $files[$file] = $record['existing'][$file] ? $this->history($file, $id)['content'] : null;
        }
        return $files;
    }

    public function apply(array $input, array $files, array $replace, string $stamp): array
    {
        $before = [];
        $size = 0;
        foreach ($files as $file => $body) {
            $old = $this->read($file);
            if (isset($input['expected']) && ($old === null || hash('sha256', $old) !== $input['expected'])) {
                throw new RuntimeException('File changed on disk.');
            }
            if ($old !== null && !in_array($file, $replace, true)) {
                throw new RuntimeException("Cannot overwrite $file.");
            }
            if ($body === $old) {
                unset($files[$file]);
                continue;
            }
            if ($body !== null) {
                $this->validate($file, $body);
            }
            $before[$file] = $old;
            $size += strlen($body ?? '') + strlen($old ?? '');
            if ($size > 12000000 || count($files) > 350) {
                throw new RuntimeException('Change exceeds 350 files or 12 MB.');
            }
        }
        if (!$files) {
            throw new RuntimeException('No changes to apply.');
        }
        $digest = hash('sha256', serialize([$this->module, $files, $before]));
        if (!isset($input['apply']) && !isset($input['expected'])) {
            return ['files' => $files, 'before' => $before, 'stamp' => $stamp, 'apply' => $digest];
        }
        if (!isset($input['expected']) && $digest !== $input['apply']) {
            throw new RuntimeException('Preview changed. Review again.');
        }
        $id = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(5));
        $backup = $this->backupRoot() . "/$id";
        $created = $written = [];
        $record = ['module' => $this->module, 'after' => [], 'existing' => []];
        $this->directory($backup);
        foreach ($before as $file => $old) {
            $record['existing'][$file] = $old !== null;
            $record['after'][$file] = $files[$file] === null ? null : hash('sha256', $files[$file]);
            if ($old !== null) {
                $path = "$backup/$this->module/$file.bak";
                $this->directory(dirname($path));
                $this->write($path, $old);
            }
        }
        try {
            foreach ($files as $file => $body) {
                clearstatcache();
                if ($this->read($file) !== $before[$file]) {
                    throw new RuntimeException("$file changed during write.");
                }
                $path = $this->path($file);
                $this->directory(dirname($path), $created);
                $this->put($path, $body, $before[$file] !== null);
                $written[] = $file;
            }
            $this->write("$backup/changes.json", json_encode($record, JSON_THROW_ON_ERROR));
        } catch (Throwable $error) {
            foreach (array_reverse($written) as $file) {
                $this->put($this->path($file), $before[$file], $files[$file] !== null);
            }
            foreach (array_reverse($created) as $path) {
                @rmdir($path);
            }
            throw $error;
        }
        return ['created' => array_keys($files), 'revision' => $id];
    }

    private function put(string $path, ?string $body, bool $replace): void
    {
        if ($body === null) {
            if (!unlink($path)) {
                throw new RuntimeException("Cannot remove $path.");
            }
        } elseif (!$replace) {
            $this->write($path, $body);
        } else {
            $tmp = $path . '.' . bin2hex(random_bytes(8));
            $this->write($tmp, $body);
            if (!chmod($tmp, fileperms($path) & 0777) || !rename($tmp, $path)) {
                unlink($tmp);
                throw new RuntimeException("Cannot replace $path.");
            }
        }
    }
    public static function validateTwig(string $file, string $body): void
    {
        if (strlen($body) > 512000) {
            throw new RuntimeException('File exceeds 500 KiB.');
        }
        // Accept project helpers without booting or rendering project code.
        $twig = new \Twig\Environment(new \Twig\Loader\ArrayLoader());
        $twig->registerUndefinedFunctionCallback(static fn($name) => new \Twig\TwigFunction($name, null));
        $twig->registerUndefinedFilterCallback(static fn($name) => new \Twig\TwigFilter($name, null));
        $twig->parse($twig->tokenize(new \Twig\Source($body, $file)));
    }

    private function validate(string $file, string $body): void
    {
        if (strlen($body) > 512000) {
            throw new RuntimeException('File exceeds 500 KiB.');
        }
        if (str_ends_with($file, '.php') || str_ends_with($file, '.phtml')) {
            $source = tmpfile();
            if (!$source || fwrite($source, $body) !== strlen($body) || !rewind($source)) {
                throw new RuntimeException('Cannot prepare PHP syntax check.');
            }
            $proc = proc_open([PHP_BINARY, '-n', '-l'], [$source, ['pipe', 'w'], ['redirect', 1]], $pipes);
            fclose($source);
            $output = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            if (proc_close($proc) !== 0) {
                throw new RuntimeException("$file — $output");
            }
        } elseif (str_ends_with($file, '.twig')) {
            self::validateTwig($file, $body);
        } elseif (str_ends_with($file, '.json')) {
            json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        }
    }

    private function directory(string $path, array &$created = []): void
    {
        if ($path === $this->root) {
            return;
        }
        if (dirname($path) === $path) {
            throw new RuntimeException('Expected a directory inside the project.');
        }
        $this->directory(dirname($path), $created);
        if (is_link($path)) {
            throw new RuntimeException('Linked folders are unavailable.');
        }
        if (!is_dir($path)) {
            if (!mkdir($path, 0750)) {
                throw new RuntimeException('Cannot create directory.');
            }
            $created[] = $path;
        }
    }

    private function write(string $path, string $body): void
    {
        $stream = @fopen($path, 'xb');
        if (!$stream) {
            throw new RuntimeException("Cannot create $path.");
        }
        $count = fwrite($stream, $body);
        if (!fclose($stream) || $count !== strlen($body)) {
            unlink($path);
            throw new RuntimeException('Incomplete write.');
        }
    }
}
