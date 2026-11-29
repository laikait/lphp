<?php

declare(strict_types=1);

namespace App\Modules\Icons;

use App\Engine\Filter\FilterEngine;

/**
 * Render built-in and module-owned SVG icons in templates and PHP.
 *
 * @phpstan-import-type Artwork from IconCatalog
 * @phpstan-import-type Entry from IconCatalog
 */
final class IconFactory
{
    private const NAME = '/\A(?:([a-z][a-z0-9_-]{0,63}):)?([a-z0-9][a-z0-9_-]{0,99})\z/';
    private const WEIGHTS = ['thin' => 1, 'normal' => null, 'bold' => 3];

    /** @var array<string, array<string, Artwork>> */
    private array $custom = [];

    /** @var array<string, array{string, string}> */
    private array $aliases = [];

    private readonly IconCatalog $builtIn;
    private ?string $idScope = null;
    private int $sequence = 0;

    public function __construct(private readonly FilterEngine $filters)
    {
        $this->builtIn = new IconCatalog();
    }

    /** Register module-owned static SVG once, typically during module boot. */
    public function register(string $name, string $svg, string $variant = 'outline'): void
    {
        $parts = self::split($name);
        if ($parts === null || isset(IconCatalog::VARIANTS[$parts[0]])
            || !\in_array($variant, ['outline', 'filled'], true)) {
            throw new \InvalidArgumentException('Custom icons use a module namespace and an outline or filled variant.');
        }
        if (isset($this->aliases[$name]) || isset($this->custom[$name][$variant])) {
            throw new \InvalidArgumentException('An icon variant or alias is already registered for ' . $name . '.');
        }

        $this->custom[$name][$variant] = SvgIcon::parse($svg);
    }

    /** Register a semantic name for a built-in icon, a module icon, or another alias. */
    public function alias(string $name, string $target): void
    {
        $parts = self::split($name);
        $destination = self::split($target);
        if ($parts === null || isset(IconCatalog::VARIANTS[$parts[0]]) || $destination === null) {
            throw new \InvalidArgumentException('An icon alias needs a custom namespace and a valid target name.');
        }
        if (isset($this->custom[$name]) || isset($this->aliases[$name])) {
            throw new \InvalidArgumentException('An icon or alias is already registered for ' . $name . '.');
        }
        if ($this->resolve($destination) === $parts) {
            throw new \InvalidArgumentException('An icon alias cannot refer to itself through any alias.');
        }

        $this->aliases[$name] = $destination;
    }

    public function has(string $name, ?string $variant = null): bool
    {
        $parts = self::split($name);

        if ($parts === null) {
            return false;
        }
        $parts = $this->resolve($parts);

        return $this->lookup($parts, $variant ?? self::defaultVariant($parts[0])) !== null;
    }

    /** @param array<string, mixed> $options */
    public function render(string $name, array $options = []): string
    {
        [$parts, $variant, [$attributes, $body], $options] = $this->select($name, $options);
        [$pack, $slug] = $parts;

        $size = $options['size'] ?? 24;
        if (!\is_int($size) || $size < 1 || $size > 512) {
            throw new \InvalidArgumentException('Icon size must be an integer between 1 and 512.');
        }
        if ($pack === 'flag' && $variant === IconCatalog::WIDE_FLAG) {
            $attributes['preserveAspectRatio'] = 'xMidYMid meet';
            $attributes['width'] = (string) $size;
            $attributes['height'] = (string) ($size / 2);
        } else {
            $dimensions = \explode(' ', $attributes['viewBox']);
            $width = (float) $dimensions[2];
            $height = (float) $dimensions[3];
            $longest = \max($width, $height);
            $attributes['width'] = (string) \max(1, \round($width / $longest * $size));
            $attributes['height'] = (string) \max(1, \round($height / $longest * $size));
        }
        if ($pack !== 'flag') {
            $attributes['fill'] ??= 'currentColor';
        }

        $class = $options['class'] ?? '';
        $label = $options['label'] ?? '';
        if (!\is_string($class) || !\is_string($label)) {
            throw new \InvalidArgumentException('Icon class and label must be strings.');
        }
        $attributes['class'] = \trim('lphp-icon ' . $class);
        $attributes['focusable'] = 'false';
        if (\trim($label) === '') {
            $attributes['aria-hidden'] = 'true';
        } else {
            $attributes['role'] = 'img';
            $attributes['aria-label'] = $label;
        }

        $color = $options['color'] ?? null;
        if ($color === 'brand') {
            $color = $pack === 'brand' ? $this->builtIn->brandColor($slug) : null;
            if ($color === null) {
                throw new \InvalidArgumentException('This icon has no brand color.');
            }
        }
        if ($color !== null) {
            if (!\is_string($color) || !SvgIcon::color($color)) {
                throw new \InvalidArgumentException('Icon color must be a named or hexadecimal color.');
            }
            $attributes['color'] = $color;
        }
        $weight = $options['weight'] ?? 'normal';
        if (!\is_string($weight) || !\array_key_exists($weight, self::WEIGHTS)) {
            throw new \InvalidArgumentException('Icon weight must be thin, normal, or bold.');
        }
        $stroke = $options['stroke_width'] ?? self::WEIGHTS[$weight];
        if ($stroke !== null && $variant === 'outline') {
            if ((!\is_int($stroke) && !\is_float($stroke)) || !\is_finite($stroke) || $stroke < 0 || $stroke > 8) {
                throw new \InvalidArgumentException('Icon stroke width must be between 0 and 8.');
            }
            $attributes['stroke-width'] = (string) $stroke;
        }

        $scope = null;
        if (isset($options['sprite'])) {
            $scope = IconSprite::scope(IconSprite::name($options['sprite']), self::canonical($parts), $variant);
            $body = IconSprite::reference($scope, $attributes['viewBox']);
            unset($attributes['id']);
        }
        if (isset($options['flip'])) {
            if ($options['flip'] !== 'rtl') {
                throw new \InvalidArgumentException('Icon flip must be rtl.');
            }
            $body = '<g class="lphp-icon-mirror">' . $body . '</g>';
        }
        $body .= IconBadge::render($attributes['viewBox'], $options['badge'] ?? null, $options['badge_position'] ?? 'bottom-right');

        $svg = '<svg xmlns="http://www.w3.org/2000/svg"' . SvgIcon::markup($attributes) . '>' . $body . '</svg>';
        if (SvgIcon::hasReferences($svg)) {
            if ($scope === null) {
                $this->idScope ??= \bin2hex(\random_bytes(8));
                $scope = $this->idScope . '-' . ++$this->sequence;
            }
            $svg = SvgIcon::namespaced($svg, $scope);
        }

        return $svg;
    }

    /** @param list<string|array{name: string, variant?: string}> $icons */
    public function sprite(string $name, array $icons): string
    {
        $name = IconSprite::name($name);
        $symbols = [];
        foreach ($icons as $entry) {
            $iconName = \is_array($entry) ? ($entry['name'] ?? null) : $entry;
            if (!\is_string($iconName)) {
                throw new \InvalidArgumentException('A sprite entry needs an icon name.');
            }
            $options = \is_array($entry) && isset($entry['variant']) ? ['variant' => $entry['variant']] : [];
            [$parts, $variant, [$attributes, $body]] = $this->select($iconName, $options);
            $scope = IconSprite::scope($name, self::canonical($parts), $variant);
            $symbols[$scope] ??= IconSprite::symbol($scope, $attributes, $body);
        }
        if ($symbols === []) {
            return '';
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" class="lphp-icon-sprite" width="0" height="0" aria-hidden="true" focusable="false">'
            . \implode('', $symbols) . '</svg>';
    }

    /** @return array<string, list<Entry>> catalog metadata keyed by pack */
    public function catalog(): array
    {
        $packs = [];
        foreach (\array_keys(IconCatalog::VARIANTS) as $pack) {
            $packs[$pack] = $this->builtIn->entries($pack);
        }
        foreach ($this->custom as $name => $variants) {
            [$pack, $slug] = \explode(':', $name, 2);
            $packs[$pack][] = [
                'name' => $name,
                'title' => \ucwords(\str_replace(['-', '_'], ' ', $slug)),
                'category' => $pack,
                'variants' => \array_keys($variants),
                'keywords' => [],
            ];
        }
        if ($this->aliases !== []) {
            $entries = [];
            foreach ($packs as $packEntries) {
                foreach ($packEntries as $entry) {
                    $entries[$entry['name']] = $entry;
                }
            }
            foreach ($this->aliases as $name => $target) {
                $entry = $entries[self::canonical($this->resolve($target))] ?? null;
                if ($entry !== null) {
                    [$pack, $slug] = \explode(':', $name, 2);
                    $packs[$pack][] = [
                        'name' => $name,
                        'title' => \ucwords(\str_replace(['-', '_'], ' ', $slug)),
                        'category' => $pack,
                        'keywords' => [$entry['name'], ...$entry['keywords']],
                    ] + $entry;
                }
            }
        }

        return $packs;
    }

    /**
     * @param array<string, mixed> $options
     * @return array{array{string, string}, string, Artwork, array<string, mixed>}
     */
    private function select(string $name, array $options): array
    {
        $requested = self::split($name) ?? throw new \InvalidArgumentException('Invalid icon name.');
        $canonical = self::canonical($requested);
        $filtered = $this->filters->apply('icon.options', $options, $canonical);
        if (\is_array($filtered)) {
            $options = [...$options, ...$filtered];
        }
        $parts = $this->resolve($requested);
        $variant = $options['variant'] ?? self::defaultVariant($parts[0]);
        if (!\is_string($variant) || ($artwork = $this->lookup($parts, $variant)) === null) {
            throw new \InvalidArgumentException('Unknown icon or variant: ' . $canonical);
        }

        return [$parts, $variant, $artwork, $options];
    }

    /**
     * @param array{string, string} $parts
     * @return array{string, string}
     */
    private function resolve(array $parts): array
    {
        while (isset($this->aliases[$name = self::canonical($parts)])) {
            $parts = $this->aliases[$name];
        }

        return $parts;
    }

    /** @param array{string, string} $parts */
    private static function canonical(array $parts): string
    {
        return $parts[0] === 'ui' ? $parts[1] : $parts[0] . ':' . $parts[1];
    }

    /** @return array{string, string}|null */
    private static function split(string $name): ?array
    {
        if (\preg_match(self::NAME, $name, $parts) !== 1) {
            return null;
        }

        return [$parts[1] === '' ? 'ui' : $parts[1], $parts[2]];
    }

    private static function defaultVariant(string $pack): string
    {
        return IconCatalog::VARIANTS[$pack][0] ?? 'outline';
    }

    /** @param array{string, string} $parts
     *  @return Artwork|null
     */
    private function lookup(array $parts, string $variant): ?array
    {
        [$pack, $slug] = $parts;

        return isset(IconCatalog::VARIANTS[$pack])
            ? $this->builtIn->find($pack, $slug, $variant)
            : ($this->custom[$pack . ':' . $slug][$variant] ?? null);
    }
}
