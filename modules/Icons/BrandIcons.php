<?php

declare(strict_types=1);

namespace App\Modules\Icons;

use Composer\InstalledVersions;

/**
 * @internal Reads the official pack and its per-logo metadata from Composer.
 * @phpstan-import-type Artwork from IconCatalog
 * @phpstan-import-type Entry from IconCatalog
 */
final class BrandIcons
{
    private readonly ?string $path;

    /** @var array<string, Artwork|null> */
    private array $icons = [];

    /** @var list<Entry>|null */
    private ?array $entries = null;

    /** @var array<string, string> */
    private array $colors = [];

    public function __construct()
    {
        if (!\class_exists(\DOMDocument::class)) {
            $this->path = null;

            return;
        }
        $package = 'simple-icons/simple-icons';
        $local = \dirname(__DIR__, 2) . '/vendor/lphp-icons/' . $package;
        $this->path = \is_dir($local) ? $local : (InstalledVersions::isInstalled($package) ? InstalledVersions::getInstallPath($package) : null);
    }

    /** @return Artwork|null */
    public function find(string $slug): ?array
    {
        if (!\array_key_exists($slug, $this->icons)) {
            $source = $this->read('/icons/' . $slug . '.svg');
            $this->icons[$slug] = $source === null ? null : SvgIcon::parse($source, import: true);
        }

        return $this->icons[$slug];
    }

    /** @return list<Entry> */
    public function entries(): array
    {
        if ($this->entries !== null) {
            return $this->entries;
        }
        $source = $this->read('/data/simple-icons.json');
        if ($source === null) {
            return $this->entries = [];
        }
        /** @var list<array{title: string, slug?: string, hex?: string, source: string, aliases?: array{aka?: list<string>}, guidelines?: string, license?: array{type: string, url?: string}}> $data */
        $data = \json_decode($source, true, 512, \JSON_THROW_ON_ERROR);
        $entries = [];
        foreach ($data as $item) {
            $slug = $item['slug'] ?? self::slug($item['title']);
            $entry = [
                'name' => 'brand:' . $slug,
                'title' => $item['title'],
                'category' => 'Brands',
                'variants' => ['logo'],
                'keywords' => $item['aliases']['aka'] ?? [],
                'source' => $item['source'],
            ];
            if (isset($item['guidelines'])) {
                $entry['guidelines'] = $item['guidelines'];
            }
            if (isset($item['license'])) {
                $entry['license'] = $item['license'];
            }
            if (isset($item['hex']) && \preg_match('/\A[0-9a-f]{6}\z/i', $item['hex']) === 1) {
                $entry['color'] = $this->colors[$slug] = '#' . \strtolower($item['hex']);
            }
            $entries[] = $entry;
        }

        return $this->entries = $entries;
    }

    public function color(string $slug): ?string
    {
        $this->entries();

        return $this->colors[$slug] ?? null;
    }

    /** Matches the filename rules in the installed Simple Icons SDK. */
    private static function slug(string $title): string
    {
        $normalized = \strtr(\mb_strtolower($title, 'UTF-8'), [
            '+' => 'plus', '.' => 'dot', '&' => 'and', 'đ' => 'd', 'ħ' => 'h', 'ı' => 'i',
            'ĸ' => 'k', 'ŀ' => 'l', 'ł' => 'l', 'ß' => 'ss', 'ŧ' => 't', 'ø' => 'o',
        ]);

        return (string) \preg_replace('/[^a-z0-9]/', '', \Normalizer::normalize($normalized, \Normalizer::FORM_D) ?: $normalized);
    }

    private function read(string $relativePath): ?string
    {
        if ($this->path === null || !\is_file($file = $this->path . $relativePath)) {
            return null;
        }
        $data = \file_get_contents($file);

        return $data === false ? throw new \RuntimeException('Could not read the installed brand icon pack.') : $data;
    }
}
