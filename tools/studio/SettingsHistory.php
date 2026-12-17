<?php

declare(strict_types=1);

/** Serializes Studio writers. Audit metadata never contains configuration values. */
final class SettingsHistory
{
    private const ID = '/^\d{8}-\d{6}-\d{6}-[a-f0-9]{16}$/D';

    private static function directory(string $root, string $name, bool $create = false): string
    {
        foreach (['system', 'Backups', $name] as $part) {
            LocalSettings::directory($root .= '/' . $part, $create);
        }
        return $root;
    }

    private static function writePrivate(string $path, string $contents): void
    {
        $file = fopen($path, 'xb');
        if (!$file) {
            throw new RuntimeException('Cannot create settings backup.');
        }
        try {
            if (!chmod($path, 0600) || fwrite($file, $contents) !== strlen($contents) || !fflush($file)) {
                throw new RuntimeException('Cannot save settings backup.');
            }
        } finally {
            fclose($file);
        }
    }

    private static function replace(string $path, ?string $value, int $mode): void
    {
        if ($value === null) {
            if (!unlink($path)) {
                throw new RuntimeException('Cannot undo file creation.');
            }
            return;
        }
        $dir = dirname($path);
        if (!is_writable($dir)) {
            throw new RuntimeException('Settings directory is read-only.');
        }
        $tmp = tempnam($dir, '.studio-');
        try {
            if (!$tmp || dirname($tmp) !== $dir || file_put_contents($tmp, $value) !== strlen($value)
                || !chmod($tmp, $mode) || !rename($tmp, $path)) {
                throw new RuntimeException('Settings write failed.');
            }
        } finally {
            if ($tmp && is_file($tmp)) {
                unlink($tmp);
            }
        }
    }

    /** All inputs come from validated server-side edit plans, never client paths. */
    public static function commit(string $root, array $writes, string $operation): array
    {
        $history = self::directory($root, 'studio-history', true);
        $lock = fopen($history, 'r');
        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock settings history.');
        }
        $time = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $id = $time->format('Ymd-His-u') . '-' . bin2hex(random_bytes(8));
        $files = $done = $modes = [];
        $journal = "$history/$id.pending";
        try {
            clearstatcache(true);
            foreach ($writes as $write) {
                $path = $write['path'];
                $name = substr($path, strlen($root) + 1);
                LocalSettings::directory(dirname($path), true);
                if (isset($files[$name]) || LocalSettings::read($path) !== $write['source']) {
                    throw new RuntimeException('Configuration changed. Reload before editing.');
                }
                $private = $write['private'] ?? false;
                $modes[$path] = $private ? 0600 : ($write['source'] === null ? 0640 : fileperms($path) & 0777);
                $backup = null;
                if ($write['source'] !== null) {
                    $dir = self::directory($root, $private ? 'studio-env' : 'studio-config', true);
                    $backup = $id . '-' . $write['suffix'] . '.bak';
                    self::writePrivate("$dir/$backup", $write['source']);
                }
                $files[$name] = ['backup' => $backup, 'before' => hash('sha256', $write['source'] ?? ''), 'after' => hash('sha256', $write['next'])];
            }
            $record = ['id' => $id, 'time' => $time->format(DATE_ATOM), 'operation' => $operation, 'files' => $files];
            self::writePrivate($journal, json_encode($record, JSON_THROW_ON_ERROR));
            foreach ($writes as $write) {
                $path = $write['path'];
                clearstatcache(true);
                if (LocalSettings::read($path) !== $write['source']) {
                    throw new RuntimeException('Concurrent settings change.');
                }
                self::replace($path, $write['next'], $modes[$path]);
                $done[] = $write;
            }
            if (!rename($journal, "$history/$id.json")) {
                throw new RuntimeException('Cannot finalize settings history.');
            }
            return ['id' => $id, 'backup' => reset($files)['backup']];
        } catch (Throwable $error) {
            $failed = false;
            foreach (array_reverse($done) as $write) {
                try {
                    $path = $write['path'];
                    if (LocalSettings::read($path) !== $write['next']) {
                        $failed = true;
                        continue;
                    }
                    self::replace($path, $write['source'], $modes[$path]);
                } catch (Throwable) {
                    $failed = true;
                }
            }
            if ($failed) {
                throw new RuntimeException("Rollback incomplete. Review system/Backups/studio-history/$id.pending and private backups.");
            }
            if (is_file($journal)) {
                unlink($journal);
            }
            throw $error;
        } finally {
            fclose($lock);
        }
    }

    private static function read(string $root, string $id): array
    {
        if (!preg_match(self::ID, $id)) {
            throw new RuntimeException('Invalid history entry.');
        }
        $json = LocalSettings::read(self::directory($root, 'studio-history') . "/$id.json");
        if (!$json) {
            throw new RuntimeException('History entry missing.');
        }
        return json_decode($json, true, 12, JSON_THROW_ON_ERROR);
    }

    private static function reversible(array $record): bool
    {
        foreach ($record['files'] as $name => $item) {
            if (!$item['backup'] || !str_starts_with($name, 'config/') || !str_ends_with($name, '.php')) {
                return false;
            }
        }
        return true;
    }

    public static function timeline(string $root, int $offset): array
    {
        $dir = self::directory($root, 'studio-history');
        $events = [];
        $paths = array_reverse(glob("$dir/*.json") ?: []);
        foreach (array_slice($paths, max(0, $offset), 40) as $path) {
            $id = basename($path, '.json');
            $entry = self::read($root, $id);
            $events[] = ['id' => $id,'time' => $entry['time'],'operation' => $entry['operation'],
                'files' => array_keys($entry['files']), 'reversible' => self::reversible($entry)];
        }
        return ['events' => $events,'count' => count($paths),'pending' => count(glob("$dir/*.pending") ?: [])];
    }

    public static function rollbackPlans(string $root, string $id): array
    {
        $record = self::read($root, $id);
        if (!self::reversible($record)) {
            throw new RuntimeException('This change requires manual recovery.');
        }
        $dir = self::directory($root, 'studio-config');
        $plans = [];
        foreach ($record['files'] as $name => $item) {
            $backup = $item['backup'];
            if (basename($backup) !== $backup || !str_starts_with($backup, "$id-")
                || hash('sha256', LocalSettings::read("$dir/$backup") ?? '') !== $item['before']) {
                throw new RuntimeException('Backup changed. Restore cancelled.');
            }
            $plans[] = ['operation' => 'restore','file' => substr($name, 7),'revision' => $item['after'],'backup' => $backup];
        }
        return $plans;
    }
}
