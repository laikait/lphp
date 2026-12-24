<?php

declare(strict_types=1);

namespace App\Engine\Asset;

/**
 * Joined stylesheets and scripts, kept as plain files between requests.
 *
 * Deliberately not the application Cache: that is "array" by default, which is
 * gone when the request ends, and a sealed, expiring entry is the wrong shape
 * for what is simply a file. The key is a hash of the members' names, sizes and
 * modification times, so a changed member is a new file and nothing here has to
 * decide when an entry is stale. `cache:clear` removes the directory.
 *
 * Every failure is silent: a directory that cannot be written costs the
 * request one join, which is what happened before this class existed.
 */
final class BundleStore
{
    /** Orphans from edited files are removed once they are this old. */
    private const MAX_AGE = 604800;

    public function __construct(private readonly string $directory) {}

    public function get(string $key, string $type): ?string
    {
        $contents = @\file_get_contents($this->file($key, $type));

        return $contents === false ? null : $contents;
    }

    public function put(string $key, string $type, string $body): void
    {
        if (!\is_dir($this->directory) && !@\mkdir($this->directory, 0o775, true) && !\is_dir($this->directory)) {
            return;
        }

        $file = $this->file($key, $type);
        $temporary = $file . '.' . \bin2hex(\random_bytes(4)) . '.tmp';

        // Written elsewhere and renamed, so a concurrent reader sees the whole
        // file or none of it.
        if (@\file_put_contents($temporary, $body) === false || !@\rename($temporary, $file)) {
            @\unlink($temporary);

            return;
        }

        $this->prune(self::MAX_AGE);
    }

    /** Remove stored bundles not written for $seconds; a write only happens when a member changed. */
    public function prune(int $seconds): void
    {
        foreach (@\glob($this->directory . '/*') ?: [] as $file) {
            if (\is_file($file) && \filemtime($file) < \time() - $seconds) {
                @\unlink($file);
            }
        }
    }

    private function file(string $key, string $type): string
    {
        return $this->directory . '/' . $key . '.' . $type;
    }
}
