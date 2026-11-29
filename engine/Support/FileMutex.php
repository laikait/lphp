<?php

declare(strict_types=1);

namespace App\Engine\Support;

use App\Engine\Error\FrameworkException;

/** Serializes short operations on related files. Keep the mutex file in place. */
final class FileMutex
{
    /**
     * @template T
     *
     * @param \Closure(): T $operation
     *
     * @return T
     */
    public static function run(string $file, \Closure $operation): mixed
    {
        $handle = @\fopen($file, 'cb');

        if ($handle === false) {
            throw new FrameworkException('Could not open the lock file ' . $file . '.');
        }

        try {
            if (!@\flock($handle, \LOCK_EX)) {
                throw new FrameworkException('Could not acquire the lock ' . $file . '.');
            }

            return $operation();
        } finally {
            \fclose($handle);
        }
    }
}
