<?php

declare(strict_types=1);

namespace App\Modules\Icons;

/** @internal Same-document SVG symbols for a selected set of icons. */
final class IconSprite
{
    public static function name(mixed $name): string
    {
        if (!\is_string($name) || \preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/', $name) !== 1) {
            throw new \InvalidArgumentException('A sprite name must be a lowercase identifier.');
        }

        return $name;
    }

    public static function scope(string $name, string $icon, string $variant): string
    {
        return 'sprite-' . \substr(\hash('sha256', $name . "\0" . $icon . "\0" . $variant), 0, 24);
    }

    /** @param array<string, string> $attributes */
    public static function symbol(string $scope, array $attributes, string $body): string
    {
        $symbol = ['id' => 'lphp-' . $scope, 'viewBox' => $attributes['viewBox']];
        if (isset($attributes['overflow'])) {
            $symbol['overflow'] = $attributes['overflow'];
        }
        if (isset($attributes['id'])) {
            $body = '<g' . SvgIcon::markup(['id' => $attributes['id']]) . '>' . $body . '</g>';
        }

        return SvgIcon::namespaced('<symbol' . SvgIcon::markup($symbol) . '>' . $body . '</symbol>', $scope);
    }

    public static function reference(string $scope, string $viewBox): string
    {
        [$x, $y, $width, $height] = \explode(' ', $viewBox);

        return '<use' . SvgIcon::markup(['href' => '#lphp-' . $scope, 'x' => $x, 'y' => $y, 'width' => $width, 'height' => $height]) . '/>';
    }
}
