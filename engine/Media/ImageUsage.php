<?php

declare(strict_types=1);

namespace App\Engine\Media;

use App\Engine\Core\Application;
use App\Engine\Storage\LocalDisk;

/** Call after committing article content. Document identifiers stay private. */
final class ImageUsage
{
    private LocalDisk $index;

    public function __construct(Application $app)
    {
        $this->index = new LocalDisk($app->basePath('system/Storage/editor-usage'));
    }

    public function sync(string $document, string $html): void
    {
        if (\trim($document) === '') {
            throw new \InvalidArgumentException('Provide a unique document key.');
        }
        $key = \hash('sha256', $document) . '.json';
        $doc = new \DOMDocument();
        $doc->loadHTML('<!doctype html><meta charset="utf-8"><body>' . $html . '</body>', \LIBXML_NONET | \LIBXML_NOERROR | \LIBXML_NOWARNING);
        $paths = [];
        foreach ($doc->getElementsByTagName('img') as $image) {
            $path = \parse_url($image->getAttribute('src'), PHP_URL_PATH);
            if (\is_string($path)) {
                $paths[$path] = true;
            }
        }
        if ($paths === []) {
            if ($this->index->exists($key)) {
                $this->index->delete($key);
            }
            return;
        }
        $this->index->put($key, \json_encode(\array_keys($paths), JSON_THROW_ON_ERROR));
    }

    /** @return array<string,int> */
    public function counts(): array
    {
        $counts = [];
        foreach ($this->index->files() as $file) {
            foreach (\json_decode($this->index->get($file), true, flags: JSON_THROW_ON_ERROR) as $path) {
                $counts[$path] = ($counts[$path] ?? 0) + 1;
            }
        }
        return $counts;
    }
}
