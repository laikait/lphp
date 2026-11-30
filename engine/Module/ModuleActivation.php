<?php

declare(strict_types=1);

namespace App\Engine\Module;

use App\Engine\Support\Path;

/** Local module switches, shared by normal and asset-only boot. */
final class ModuleActivation
{
    public const FILE = 'system/Runtime/module-activation.json';

    private readonly string $path;

    public function __construct(string $basePath)
    {
        $this->path = Path::join($basePath, self::FILE);
    }

    /** @return array<string, bool> */
    public function read(): array
    {
        if (!\file_exists($this->path) && !\is_link($this->path)) {
            return [];
        }

        $bytes = @\file_get_contents($this->path);
        $state = $bytes === false ? null : \json_decode($bytes, true);
        if (!\is_array($state)) {
            throw new ModuleException(self::FILE . ' must be readable JSON containing module IDs and boolean values.');
        }

        $switches = [];
        foreach ($state as $id => $enabled) {
            if (!\is_string($id) || !Dependency::isValidId($id) || !\is_bool($enabled)) {
                throw new ModuleException(self::FILE . ' must contain module IDs and boolean values.');
            }
            $switches[$id] = $enabled;
        }

        return $switches;
    }

    /** @param \Closure(array<string, bool>): void $validate */
    public function set(string $id, bool $enabled, \Closure $validate): void
    {
        $directory = \dirname($this->path);
        if (!\is_dir($directory) && !@\mkdir($directory, 0o755, true) && !\is_dir($directory)) {
            throw new ModuleException('Could not create the directory for ' . self::FILE . '.');
        }

        $lock = @\fopen($this->path . '.lock', 'c');
        if ($lock === false) {
            throw new ModuleException('Could not lock ' . self::FILE . '.');
        }
        try {
            if (!\flock($lock, \LOCK_EX)) {
                throw new ModuleException('Could not lock ' . self::FILE . '.');
            }
            $current = $this->read();
            $next = $current;
            $next[$id] = $enabled;
            $validate($next);
            if ($next !== $current) {
                $this->write($next);
            }
        } finally {
            \fclose($lock);
        }
    }

    /** @param array<string, bool> $switches */
    private function write(array $switches): void
    {
        \ksort($switches);
        $bytes = \json_encode($switches, \JSON_PRETTY_PRINT | \JSON_THROW_ON_ERROR) . "\n";
        $temporary = $this->path . '.' . \bin2hex(\random_bytes(8));
        if (@\file_put_contents($temporary, $bytes) !== \strlen($bytes) || !@\rename($temporary, $this->path)) {
            @\unlink($temporary);

            throw new ModuleException('Could not write ' . self::FILE . '.');
        }
    }
}
