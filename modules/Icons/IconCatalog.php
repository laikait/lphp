<?php

declare(strict_types=1);

namespace App\Modules\Icons;

/**
 * @internal Versioned artwork loaded one shard at a time. Search metadata is loaded separately.
 * @phpstan-type Artwork array{array<string, string>, string}
 * @phpstan-type Entry array{name: string, title: string, category: string, variants: list<string>, keywords: list<string>, guidelines?: string, source?: string, color?: string, license?: array{type: string, url?: string}}
 */
final class IconCatalog
{
    public const WIDE_FLAG = '4x2';
    public const VARIANTS = ['ui' => ['outline', 'filled'], 'brand' => ['logo'], 'flag' => ['4x3', '1x1', self::WIDE_FLAG]];

    /** @var array<string, array<string, Artwork>> */
    private array $shards = [];

    /** @var array<string, list<Entry>> */
    private array $entries = [];

    private ?BrandIcons $brands = null;

    /** @return Artwork|null */
    public function find(string $pack, string $name, string $variant): ?array
    {
        if (\preg_match('/\A[a-z0-9][a-z0-9_-]{0,99}\z/', $name) !== 1
            || !\in_array($variant, self::VARIANTS[$pack] ?? [], true)) {
            return null;
        }
        if ($pack === 'brand') {
            return ($this->brands ??= new BrandIcons())->find($name);
        }
        $artwork = $pack === 'flag' && $variant === self::WIDE_FLAG ? '4x3' : $variant;
        $file = $pack . '-' . $artwork . '-' . self::shard($name);
        if (!isset($this->shards[$file])) {
            /** @var array<string, Artwork> $data */
            $data = self::read($file);
            $this->shards[$file] = $data;
        }

        return $this->shards[$file][$name] ?? null;
    }

    /** @return list<Entry> */
    public function entries(string $pack): array
    {
        if ($pack === 'brand') {
            return ($this->brands ??= new BrandIcons())->entries();
        }
        if (!isset(self::VARIANTS[$pack])) {
            return [];
        }
        if (!isset($this->entries[$pack])) {
            /** @var list<Entry> $entries */
            $entries = self::read($pack . '-index');
            if ($pack === 'flag') {
                foreach ($entries as $index => $entry) {
                    if (\in_array('4x3', $entry['variants'], true)) {
                        $entries[$index]['variants'][] = self::WIDE_FLAG;
                    }
                }
            }
            $this->entries[$pack] = $entries;
        }

        return $this->entries[$pack];
    }

    public static function shard(string $name): string
    {
        return \ctype_digit($name[0]) ? '0' : $name[0];
    }

    public function brandColor(string $slug): ?string
    {
        return ($this->brands ??= new BrandIcons())->color($slug);
    }

    private static function read(string $name): mixed
    {
        $path = __DIR__ . '/catalog/' . $name . '.json';
        if (!\is_file($path)) {
            return [];
        }
        $data = \file_get_contents($path);
        if ($data === false) {
            throw new \RuntimeException('Could not read icon catalog ' . $name . '.');
        }

        return \json_decode($data, true, 512, \JSON_THROW_ON_ERROR);
    }
}
