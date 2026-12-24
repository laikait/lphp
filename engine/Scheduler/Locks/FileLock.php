<?php

declare(strict_types=1);

namespace App\Engine\Scheduler\Locks;

use App\Engine\Scheduler\OwnedScheduleLock;
use App\Engine\Scheduler\ScheduleHistory;
use App\Engine\Scheduler\SchedulerException;
use App\Engine\Support\FileMutex;

/**
 * One file per held lock, under system/Schedule.
 *
 * Serialize changes to the lease files with a small filesystem mutex.
 * Releasing the mutex does not release the lease. The mutex is held only
 * while reading or changing a lease, never while a task runs.
 */
final class FileLock implements OwnedScheduleLock, ScheduleHistory
{
    public const EXTENSION = '.lock';

    /** Run records; not locks, so flush() leaves them. */
    public const HISTORY_EXTENSION = '.last';

    public function __construct(
        private readonly string $directory,
        private readonly int $permissions = 0o775,
    ) {}

    public function describe(): string
    {
        return 'file ' . $this->directory;
    }

    public function acquire(string $key, int $seconds, ?string $owner = null): bool
    {
        $this->ensureDirectory();

        $file = $this->pathFor($key);

        return FileMutex::run($this->mutex(), function () use ($file, $key, $seconds, $owner): bool {
            $record = $this->read($file);

            return ($record === null || $record['expiresAt'] <= \time())
                && $this->write($file, $key, $seconds, $owner);
        });
    }

    public function release(string $key, ?string $owner = null): bool
    {
        $file = $this->pathFor($key);

        return \is_dir($this->directory) && FileMutex::run($this->mutex(), function () use ($file, $owner): bool {
            return ($owner === null || ($this->read($file)['owner'] ?? null) === $owner) && \is_file($file) && @\unlink($file);
        });
    }

    public function heldUntil(string $key): ?int
    {
        $record = $this->read($this->pathFor($key));

        if ($record === null || $record['expiresAt'] <= \time()) {
            return null;
        }

        return $record['expiresAt'];
    }

    public function lastRun(string $key): ?int
    {
        $file = $this->pathFor($key, self::HISTORY_EXTENSION);

        if (!\is_file($file)) {
            return null;
        }

        $contents = @\file_get_contents($file);

        if ($contents === false) {
            throw SchedulerException::unusableHistory($file);
        }

        return \ctype_digit($contents) ? (int) $contents : null;
    }

    public function recordRun(string $key, int $time): void
    {
        $this->ensureDirectory();

        $file = $this->pathFor($key, self::HISTORY_EXTENSION);

        FileMutex::run($this->mutex(), static function () use ($file, $time): void {
            $temporary = $file . '.tmp';

            if (@\file_put_contents($temporary, (string) $time) !== \strlen((string) $time) || !@\rename($temporary, $file)) {
                @\unlink($temporary);

                throw SchedulerException::unusableHistory($file);
            }
        });
    }

    public function held(): array
    {
        $keys = [];

        foreach ($this->files() as $file) {
            $record = $this->read($file);

            if ($record !== null && $record['expiresAt'] > \time()) {
                $keys[] = $record['key'];
            }
        }

        \sort($keys);

        return $keys;
    }

    /**
     * Remove every lock, held or not.
     *
     * Used by `schedule:unlock --all`. Deliberately not called by anything
     * automatic: a lock that looks stuck is usually a task still running, and
     * clearing it on a schedule's behalf is how the overlap this class exists
     * to prevent gets reintroduced.
     */
    public function flush(): int
    {
        if (!\is_dir($this->directory)) {
            return 0;
        }

        return FileMutex::run($this->mutex(), function (): int {
            $removed = 0;

            foreach ($this->files() as $file) {
                if (@\unlink($file)) {
                    ++$removed;
                }
            }

            return $removed;
        });
    }

    /** @return list<string> */
    private function files(): array
    {
        $found = \glob($this->directory . \DIRECTORY_SEPARATOR . '*' . self::EXTENSION);

        return $found === false ? [] : $found;
    }

    private function mutex(): string
    {
        return $this->directory . \DIRECTORY_SEPARATOR . '.mutex';
    }

    private function write(string $file, string $key, int $seconds, ?string $owner): bool
    {
        $payload = \json_encode([
            'key' => $key,
            'acquiredAt' => \time(),
            'expiresAt' => \time() + \max(1, $seconds),
            'pid' => \getmypid(),
            'host' => \gethostname(),
            'owner' => $owner,
        ], \JSON_PRETTY_PRINT | \JSON_THROW_ON_ERROR);

        $temporary = $file . '.tmp';

        if (@\file_put_contents($temporary, $payload) === \strlen($payload) && @\rename($temporary, $file)) {
            return true;
        }

        @\unlink($temporary);

        return false;
    }

    /** @return array{key: string, expiresAt: int, owner: ?string}|null */
    private function read(string $file): ?array
    {
        if (!\is_file($file)) {
            return null;
        }

        $contents = @\file_get_contents($file);

        if ($contents === false || $contents === '') {
            return null;
        }

        /** @var mixed $decoded */
        $decoded = \json_decode($contents, true);

        if (!\is_array($decoded) || !\is_string($decoded['key'] ?? null) || !\is_int($decoded['expiresAt'] ?? null)) {
            return null;
        }

        return [
            'key' => $decoded['key'],
            'expiresAt' => $decoded['expiresAt'],
            'owner' => \is_string($decoded['owner'] ?? null) ? $decoded['owner'] : null,
        ];
    }

    /**
     * A readable name plus a hash.
     *
     * The hash is what makes it correct -- keys may hold characters a filename
     * may not, and "Billing" and "billing" are one file on Windows. The
     * readable half is what makes a directory listing useful at the moment
     * somebody is looking at it wondering why a task is being skipped.
     */
    private function pathFor(string $key, string $extension = self::EXTENSION): string
    {
        $safe = \preg_replace('/[^A-Za-z0-9._-]+/', '-', $key) ?? 'lock';

        return $this->directory . \DIRECTORY_SEPARATOR
            . \substr($safe, 0, 48) . '-' . \substr(\hash('xxh128', $key), 0, 12) . $extension;
    }

    private function ensureDirectory(): void
    {
        if (\is_dir($this->directory)) {
            return;
        }

        if (!@\mkdir($this->directory, $this->permissions, true) && !\is_dir($this->directory)) {
            throw SchedulerException::unwritable($this->directory);
        }
    }
}
