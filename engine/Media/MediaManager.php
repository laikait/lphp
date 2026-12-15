<?php

declare(strict_types=1);

namespace App\Engine\Media;

use App\Engine\Config\Config;
use App\Engine\Http\StreamResponse;
use App\Engine\Http\UploadedFile;
use App\Engine\Model\Model;
use App\Engine\Storage\Disk;
use App\Engine\Storage\Storage;

final class MediaManager
{
    public function __construct(private Storage $storage, private Config $config) {}

    public function attach(Model $owner, UploadedFile $file, ?int $thumbnail = null): string
    {
        $disk = $this->disk();
        $id = \bin2hex(\random_bytes(16));
        $path = $this->folder($owner) . '/' . $id;
        $max = 10485760;
        if (!$file->isValid() || $file->size() > $max || !\is_file($file->temporaryPath())) {
            throw new \InvalidArgumentException('Invalid upload.');
        }
        $data = \file_get_contents($file->temporaryPath(), false, null, 0, $max + 1);
        if ($data === false || \strlen($data) > $max) {
            throw new \InvalidArgumentException('Unreadable or oversized upload.');
        }
        $preview = $thumbnail === null ? null : $this->resize($data, $thumbnail);
        try {
            if ($preview !== null) {
                $disk->put($path . '.png', $preview);
            }
            $disk->put($path, $data);
        } catch (\Throwable $e) {
            if ($preview !== null) {
                $disk->delete($path . '.png');
            }
            throw $e;
        }

        return $id;
    }

    /** @return list<string> */
    public function attachments(Model $owner): array
    {
        $ids = [];
        foreach ($this->disk()->files($this->folder($owner)) as $path) {
            if (\preg_match('/^[a-f0-9]{32}$/D', \basename($path))) {
                $ids[] = \basename($path);
            }
        }

        return $ids;
    }

    public function download(Model $owner, string $id, bool $thumbnail = false): StreamResponse
    {
        $path = $this->path($owner, $id) . ($thumbnail ? '.png' : '');
        $disk = $this->disk();
        $size = $disk->size($path);

        return new StreamResponse(static function () use ($disk, $path): void {
            $stream = $disk->readStream($path);
            try {
                \fpassthru($stream);
            } finally {
                \fclose($stream);
            }
        }, headers: [
            'Content-Type' => $thumbnail ? 'image/png' : 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="' . \basename($path) . '"',
            'Content-Length' => (string) $size,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function remove(Model $owner, string $id): bool
    {
        $path = $this->path($owner, $id);
        $this->disk()->delete($path . '.png');

        return $this->disk()->delete($path);
    }

    public function resize(string $data, int $maxEdge, bool $webp = false, int $quality = 85): string
    {
        if (!\extension_loaded('gd')) {
            throw new \LogicException('GD is required for thumbnails.');
        }
        $size = @\getimagesizefromstring($data);
        if (!$size || !\in_array($size[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true) || $maxEdge < 1 || $maxEdge > 4096 || \min($size[0], $size[1]) < 1 || $size[0] * $size[1] > 12000000) {
            throw new \InvalidArgumentException('Invalid image or dimensions.');
        }
        $image = @\imagecreatefromstring($data);
        if (!$image) {
            throw new \InvalidArgumentException('Image decoding failed.');
        }
        $scale = \min(1, $maxEdge / \max($size[0], $size[1]));
        $w = \max(1, (int) \round($size[0] * $scale));
        $h = \max(1, (int) \round($size[1] * $scale));
        $out = \imagecreatetruecolor($w, $h);
        if (!$out) {
            throw new \RuntimeException('Image allocation failed.');
        }
        \imagealphablending($out, false);
        \imagesavealpha($out, true);
        \imagecopyresampled($out, $image, 0, 0, 0, 0, $w, $h, $size[0], $size[1]);
        \ob_start();
        try {
            if (!($webp ? \imagewebp($out, null, $quality) : \imagepng($out))) {
                throw new \RuntimeException('Image encoding failed.');
            }

            return (string) \ob_get_contents();
        } finally {
            \ob_end_clean();
        }
    }

    private function disk(): Disk
    {
        $name = $this->config->string('media.disk');
        if (!$name) {
            throw new \LogicException('Configure media.disk with a private disk.');
        }

        return $this->storage->disk($name);
    }

    private function path(Model $owner, string $id): string
    {
        if (!\preg_match('/^[a-f0-9]{32}$/D', $id)) {
            throw new \InvalidArgumentException('Invalid attachment ID.');
        }

        return $this->folder($owner) . '/' . $id;
    }

    private function folder(Model $owner): string
    {
        $id = $owner->identity() ?? throw new \LogicException('Save the model first.');

        return 'media/' . \hash('sha256', $owner::class . "\0" . $id);
    }
}
