<?php

declare(strict_types=1);

namespace App\Engine\Metrics\Stores;

use App\Engine\Metrics\MetricsStore;

/**
 * One JSON file per machine, under an exclusive lock.
 *
 * Every web process and every worker on the machine adds to the same file, so
 * a scrape of this machine sees what its workers did as well as its requests.
 * That is also the scope: one file is one machine, which is what Prometheus
 * expects when it scrapes each instance separately.
 *
 * Each write takes the lock, reads the file, adds and writes it back -- cheap
 * for the few dozen series an application has, and a queue of lock waits on a
 * very busy machine. That is the point at which this should be Redis.
 */
final class FileStore implements MetricsStore
{
    private const FILE = 'metrics.json';

    public function __construct(private readonly string $directory) {}

    public function describe(): string
    {
        return 'file ' . $this->directory;
    }

    public function add(array $deltas): void
    {
        if ($deltas === []) {
            return;
        }

        $this->locked(\LOCK_EX, function ($handle) use ($deltas): void {
            $values = $this->read($handle);

            foreach ($deltas as $key => $delta) {
                $values[$key] = ($values[$key] ?? 0.0) + $delta;
            }

            $json = \json_encode($values, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION);
            \ftruncate($handle, 0);
            \rewind($handle);

            if (\fwrite($handle, $json) !== \strlen($json)) {
                throw new \RuntimeException('The metrics file could not be written: ' . $this->path());
            }

            \fflush($handle);
        });
    }

    public function all(): array
    {
        if (!\is_file($this->path())) {
            return [];
        }

        return $this->locked(\LOCK_SH, fn($handle): array => $this->read($handle));
    }

    public function clear(): void
    {
        if (\is_file($this->path())) {
            $this->locked(\LOCK_EX, static function ($handle): void {
                \ftruncate($handle, 0);
            });
        }
    }

    /**
     * @template T
     *
     * @param \LOCK_SH|\LOCK_EX       $mode
     * @param \Closure(resource): T $work
     *
     * @return T
     */
    private function locked(int $mode, \Closure $work): mixed
    {
        if (!\is_dir($this->directory) && !@\mkdir($this->directory, 0o775, true) && !\is_dir($this->directory)) {
            throw new \RuntimeException('The metrics directory could not be created: ' . $this->directory);
        }

        $handle = @\fopen($this->path(), 'c+');

        if ($handle === false) {
            throw new \RuntimeException('The metrics file could not be opened: ' . $this->path());
        }

        try {
            if (!\flock($handle, $mode)) {
                throw new \RuntimeException('The metrics file could not be locked: ' . $this->path());
            }

            return $work($handle);
        } finally {
            \flock($handle, \LOCK_UN);
            \fclose($handle);
        }
    }

    /**
     * @param resource $handle
     *
     * @return array<string, float>
     */
    private function read($handle): array
    {
        \rewind($handle);
        $contents = \stream_get_contents($handle);
        $decoded = \is_string($contents) && $contents !== '' ? \json_decode($contents, true) : [];
        $values = [];

        // A file that is not ours, or was cut short, starts again from nothing
        // rather than stopping every request that records a metric.
        foreach (\is_array($decoded) ? $decoded : [] as $key => $value) {
            if (\is_string($key) && (\is_int($value) || \is_float($value))) {
                $values[$key] = (float) $value;
            }
        }

        return $values;
    }

    private function path(): string
    {
        return $this->directory . \DIRECTORY_SEPARATOR . self::FILE;
    }
}
