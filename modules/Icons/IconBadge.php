<?php

declare(strict_types=1);

namespace App\Modules\Icons;

/** @internal Status markers drawn at a corner of the icon's own viewport. */
final class IconBadge
{
    private const BADGES = [
        'check' => ['#167047', '<path d="m7.5 12 3 3 6-6"/>'],
        'warning' => ['#92400e', '<path d="M12 7.4v5.1m0 3.9h.01"/>'],
        'lock' => ['#334155', '<rect x="8" y="11" width="8" height="6.3" rx="1.3"/><path d="M9.5 11V9a2.5 2.5 0 1 1 5 0v2"/>'],
        'dot' => ['#2563eb', ''],
    ];
    private const POSITIONS = ['top-left', 'top-right', 'bottom-left', 'bottom-right'];

    public static function render(string $viewBox, mixed $badge, mixed $position): string
    {
        if ($badge === null) {
            return '';
        }
        if (!\is_string($badge) || !isset(self::BADGES[$badge])) {
            throw new \InvalidArgumentException('Icon badge must be check, warning, lock, or dot.');
        }
        if (!\is_string($position) || !\in_array($position, self::POSITIONS, true)) {
            throw new \InvalidArgumentException('Invalid icon badge position.');
        }

        $bounds = \explode(' ', $viewBox);
        [$x, $y, $width, $height] = \array_map(static fn(string $value): float => (float) $value, $bounds);
        $size = \min($width, $height) * 0.5;
        if (\str_ends_with($position, 'right')) {
            $x += $width - $size;
        }
        if (\str_starts_with($position, 'bottom')) {
            $y += $height - $size;
        }
        [$color, $glyph] = self::BADGES[$badge];
        $attributes = [
            'class' => 'lphp-icon-badge', 'aria-hidden' => 'true', 'viewBox' => '0 0 24 24',
            'x' => (string) $x, 'y' => (string) $y, 'width' => (string) $size, 'height' => (string) $size,
        ];

        return '<svg' . SvgIcon::markup($attributes) . '><circle cx="12" cy="12" r="10" fill="' . $color
            . '" stroke="#fff" stroke-width="2"/><g fill="none" stroke="#fff" stroke-width="2.25" stroke-linecap="round" stroke-linejoin="round">'
            . $glyph . '</g></svg>';
    }
}
