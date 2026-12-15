<?php

declare(strict_types=1);

namespace App\Engine\Media;

use App\Engine\Core\Application;
use App\Engine\Http\JsonResponse;
use App\Engine\Http\Request;
use App\Engine\Storage\Disk;
use App\Engine\Storage\LocalDisk;
use App\Engine\Storage\Storage;
use App\Engine\Storage\StorageException;
use App\Engine\Storage\StoragePath;

/** Mount GET and POST behind the application's media permissions and CSRF protection. */
final class EditorImages
{
    private const HEADERS = ['Cache-Control' => 'private, no-store'];
    private const LIMIT = 2097152;

    public function __construct(private Application $app, private MediaManager $media) {}

    public function __invoke(Request $request): JsonResponse
    {
        $config = $this->app->config();
        $disk = $config->string('media.editor_disk');
        $limit = \max(1, \min(12582912, $config->int('media.editor_bytes') ?? self::LIMIT));
        $formats = $config->strings('media.editor_formats', ['png', 'jpg', 'jpeg', 'webp']);
        $defaultQuality = \max(1, \min(100, $config->int('media.editor_quality') ?? 85));
        $images = $disk ? $this->app->container()->get(Storage::class)->disk($disk) : new LocalDisk($this->app->basePath('public/uploads/images'), url: $request->basePath() . '/uploads/images');
        if (!\preg_match('~^/(?!/)[^\\\\\s]*$~D', (string) $images->url('sample.png'))) {
            throw new \LogicException('Set a same-site URL path for the editor image disk.');
        }
        $details = new LocalDisk($this->app->basePath('system/Storage/editor-images'));
        try {
            if ($request->isMethod('GET')) {
                $items = [];
                $counts = (new ImageUsage($this->app))->counts();
                foreach ($images->files() as $name) {
                    if (self::validName($name)) {
                        $item = self::item($images, $details, $name);
                        $items[] = $item + ['usage' => $counts[$item['src']] ?? 0];
                    }
                }
                \usort($items, static fn(array $a, array $b): int => $b['modified'] <=> $a['modified']);
                return new JsonResponse(['images' => $items, 'limit' => $limit, 'formats' => $formats, 'quality' => $defaultQuality], headers: self::HEADERS);
            }
            if (!$request->isMethod('POST')) {
                return new JsonResponse(['message' => 'Use GET or POST.'], 405, self::HEADERS);
            }
            $file = $request->file('image');
            if ($file !== null) {
                if (!\extension_loaded('gd')) {
                    return new JsonResponse(['message' => 'Enable PHP GD for image uploads.'], 503, self::HEADERS);
                }
                if (!$file->isValid() || $file->size() > $limit) {
                    throw new \InvalidArgumentException('Invalid upload or file exceeds the configured limit.');
                }
                $bytes = @\file_get_contents($file->temporaryPath(), false, null, 0, $limit + 1);
                if ($bytes === false || \strlen($bytes) > $limit) {
                    throw new \InvalidArgumentException('Cannot read image or file exceeds the configured limit.');
                }
                $type = match ($file->clientExtension()) {
                    'png' => IMAGETYPE_PNG,
                    'jpg', 'jpeg' => IMAGETYPE_JPEG,
                    'webp' => IMAGETYPE_WEBP,
                    default => null,
                };
                $dimensions = @\getimagesizefromstring($bytes);
                if (!\in_array($file->clientExtension(), $formats, true) || $type === null || $dimensions === false || $dimensions[2] !== $type) {
                    throw new \InvalidArgumentException('Choose a PNG, JPEG or WebP with a matching file extension.');
                }
                $webp = $request->input('optimize') === 'webp' && \function_exists('imagewebp');
                $quality = \filter_var($request->input('quality', $defaultQuality), FILTER_VALIDATE_INT);
                if ($quality === false || $quality < 1 || $quality > 100) {
                    throw new \InvalidArgumentException('WebP quality must be between 1 and 100.');
                }
                $replace = $request->input('action') === 'replace';
                $target = $request->input('name');
                if ($replace) {
                    if (!\is_string($target) || !self::validName($target) || !$images->exists($target)
                        || !\preg_match('/\.(png|webp)$/D', $target)) {
                        throw new \InvalidArgumentException('Select an existing PNG or WebP.');
                    }
                    $webp = \str_ends_with($target, '.webp');
                    if ($webp && !\function_exists('imagewebp')) {
                        throw new \InvalidArgumentException('WebP encoding is unavailable.');
                    }
                }
                $edge = \max(1, \min(4096, $config->int('media.editor_edge') ?? 2560));
                $encoded = $this->media->resize($bytes, $edge, $webp, $quality);
                $thumb = $this->media->resize($bytes, \min(320, $edge), $webp, $quality);
                $original = $file->displayName();
                $stem = (string) \preg_replace('/[^a-zA-Z0-9]+/', '-', \pathinfo($file->clientName(), PATHINFO_FILENAME));
                $stem = \trim(\substr($stem, 0, 80), '-');
                $name = ($stem === '' ? 'image' : $stem) . '-' . \bin2hex(\random_bytes(8)) . ($webp ? '.webp' : '.png');
                $info = ['original' => $original, 'title' => \pathinfo($original, PATHINFO_FILENAME), 'alt' => '', 'caption' => ''];
                if ($replace) {
                    $name = (string) $target;
                    $old = self::item($images, $details, $name);
                    $info = ['original' => $original, 'title' => $old['title'], 'alt' => $old['alt'],
                        'caption' => $old['caption'], 'folder' => $old['folder']];
                }
                $previous = $replace ? $images->get($name) : null;
                $preview = 'thumbnails/' . $name;
                $previousThumb = $replace && $images->exists($preview) ? $images->get($preview) : null;
                $images->put($name, $encoded);
                try {
                    $images->put($preview, $thumb);
                    self::save($details, $name, $info);
                } catch (\Throwable $e) {
                    if ($previous === null) {
                        $images->delete($name);
                    } else {
                        $images->put($name, $previous);
                    }
                    if ($previousThumb !== null) {
                        $images->put($preview, $previousThumb);
                    } elseif ($images->exists($preview)) {
                        $images->delete($preview);
                    }
                    throw $e;
                }
                return new JsonResponse(self::item($images, $details, $name), $replace ? 200 : 201, self::HEADERS);
            }
            $name = $request->input('name');
            if (!\is_string($name) || !self::validName($name) || !$images->exists($name)) {
                throw new \InvalidArgumentException('Choose an image from the library.');
            }
            if ($request->input('action') === 'delete') {
                $key = self::metadataKey($name);
                $metadata = $details->exists($key) ? $details->get($key) : null;
                if ($metadata !== null && !$details->delete($key)) {
                    return new JsonResponse(['message' => 'Could not remove the image details.'], 500, self::HEADERS);
                }
                if (!$images->delete($name)) {
                    if ($metadata !== null) {
                        $details->put($key, $metadata);
                    }
                    return new JsonResponse(['message' => 'Could not remove the image file.'], 500, self::HEADERS);
                }
                if ($images->exists('thumbnails/' . $name)) {
                    $images->delete('thumbnails/' . $name);
                }
                return new JsonResponse(['deleted' => $name], headers: self::HEADERS);
            }
            $item = self::item($images, $details, $name);
            $info = ['original' => $item['original'], 'folder' => $item['folder']];
            if ($request->input('action') === 'move') {
                $folder = $request->input('folder');
                if (!\is_string($folder) || !\preg_match('~^[\pL\pM\pN ._-]{0,60}$~uD', $folder)) {
                    throw new \InvalidArgumentException('Use up to 60 letters, numbers, spaces, dots, hyphens or underscores.');
                }
                $info['folder'] = \trim($folder);
                foreach (['title', 'alt', 'caption'] as $field) {
                    $info[$field] = $item[$field];
                }
                self::save($details, $name, $info);
                return new JsonResponse(self::item($images, $details, $name), headers: self::HEADERS);
            }
            foreach (['title', 'alt', 'caption'] as $key) {
                $value = $request->input($key, '');
                if (!\is_string($value) || !\mb_check_encoding($value, 'UTF-8') || \mb_strlen($value) > 500) {
                    throw new \InvalidArgumentException('Use up to 500 characters per field.');
                }
                $info[$key] = \trim($value);
            }
            self::save($details, $name, $info);
            return new JsonResponse(self::item($images, $details, $name), headers: self::HEADERS);
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['message' => $e->getMessage()], 422, self::HEADERS);
        }
    }

    private static function validName(string $name): bool
    {
        try {
            StoragePath::local($name);
        } catch (StorageException) {
            return false;
        }
        return (bool) \preg_match('~^[^./\\\\\x00-\x1f][^/\\\\\x00-\x1f]*\.(?:png|jpe?g|webp)$~iuD', $name);
    }

    private static function metadataKey(string $name): string
    {
        return \hash('sha256', $name) . '.json';
    }

    /** @param array<string,string> $info */
    private static function save(LocalDisk $details, string $name, array $info): void
    {
        $details->put(self::metadataKey($name), \json_encode($info, JSON_THROW_ON_ERROR));
    }

    /** @return array{name:string,src:string,thumbnail:?string,original:string,title:string,alt:string,caption:string,folder:string,size:int,modified:int} */
    private static function item(Disk $images, LocalDisk $details, string $name): array
    {
        $key = self::metadataKey($name);
        $info = $details->exists($key) ? \json_decode($details->get($key), true, flags: JSON_THROW_ON_ERROR) : [];
        return [
            'thumbnail' => $images->exists('thumbnails/' . $name) ? $images->url('thumbnails/' . $name) : null,
            'name' => $name, 'src' => (string) $images->url($name),
            'original' => $info['original'] ?? $name, 'title' => $info['title'] ?? \pathinfo($name, PATHINFO_FILENAME),
            'alt' => $info['alt'] ?? '', 'caption' => $info['caption'] ?? '',
            'folder' => $info['folder'] ?? '',
            'size' => $images->size($name), 'modified' => $images->lastModified($name),
        ];
    }
}
