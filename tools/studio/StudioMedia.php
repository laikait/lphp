<?php

declare(strict_types=1);

final class StudioMedia
{
    public const PREFIX = '/assets/core/studio/';

    public function __construct(private string $root) {}

    private function path(string $name, bool $create): string
    {
        if (!preg_match('~^(?:[A-Za-z0-9_-]{1,60}/){0,5}[A-Za-z0-9_-]{1,80}\.webp$~D', $name)) {
            throw new InvalidArgumentException('Choose a name like catalog/products/photo.webp.');
        }
        $parts = explode('/', "public/assets/studio/$name");
        $file = array_pop($parts);
        $dir = $this->root;
        foreach ($parts as $part) {
            $dir .= "/$part";
            if ($create && !file_exists($dir) && !is_link($dir) && !mkdir($dir, 0755)) {
                throw new RuntimeException('Cannot create media folder.');
            }
            if (!is_dir($dir) || realpath($dir) !== $dir) {
                throw new RuntimeException('Choose a local media folder.');
            }
        }
        return "$dir/$file";
    }

    public function save(array $input): array
    {
        $name = $input['name'];
        $source = $input['from'] ?? '';
        if ($source !== '') {
            $old = $this->path($source, false);
            if (!is_file($old) || is_link($old) || !hash_equals(hash_file('sha256', $old), $input['revision'] ?? '')) {
                throw new RuntimeException('Reopen the original image before moving it.');
            }
            $bytes = file_get_contents($old);
        } else {
            if (!function_exists('imagewebp')) {
                throw new RuntimeException('Enable GD with WebP support to save images.');
            }
            $bytes = base64_decode($input['data'], true);
            $info = $bytes && strlen($bytes) <= 4000000 ? @getimagesizefromstring($bytes) : null;
            if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)
                || $info[0] * $info[1] > 6000000 || !($image = @imagecreatefromstring($bytes))) {
                throw new InvalidArgumentException('Choose a PNG, JPEG or WebP under 4 MB and 6 megapixels.');
            }
            ob_start();
            try {
                imagepalettetotruecolor($image);
                imagewebp($image, null, max(30, min(100, (int) ($input['quality'] ?? 85))));
                $bytes = ob_get_contents();
            } finally {
                ob_end_clean();
            }
        }
        if (!$bytes || strlen($bytes) > 1000000 || (@getimagesizefromstring($bytes)[2] ?? null) !== IMAGETYPE_WEBP) {
            throw new InvalidArgumentException('Reduce dimensions or quality to fit the 1 MB preview limit.');
        }
        $file = $this->path($name, true);
        $stream = @fopen($file, 'xb');
        if (!$stream) {
            throw new RuntimeException('Choose a new image name in a writable folder.');
        }
        $written = fwrite($stream, $bytes);
        fclose($stream);
        if ($written !== strlen($bytes)) {
            unlink($file);
            throw new RuntimeException('Incomplete image write.');
        }
        if (isset($old) && !unlink($old)) {
            throw new RuntimeException('Image copied. The original could not be removed.');
        }
        return ['url'=>self::PREFIX . $name];
    }
}
