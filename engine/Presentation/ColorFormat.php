<?php

declare(strict_types=1);

namespace App\Engine\Presentation;

/** @internal A single input grammar for the browser and server. */
enum ColorFormat: string
{
    case Hex = 'hex';
    case Hexa = 'hexa';
    case Rgb = 'rgb';
    case Rgba = 'rgba';
    case Hsl = 'hsl';
    case Hsla = 'hsla';

    public function hasAlpha(): bool
    {
        return \str_ends_with($this->value, 'a');
    }

    public function withAlpha(bool $alpha): self
    {
        return self::from(\substr($this->value, 0, 3) . ($alpha ? 'a' : ''));
    }

    public function example(): string
    {
        return match ($this) {
            self::Hex => '#157568',
            self::Hexa => '#157568CC',
            self::Rgb => 'rgb(21, 117, 104)',
            self::Rgba => 'rgba(21, 117, 104, 0.8)',
            self::Hsl => 'hsl(172, 70%, 27%)',
            self::Hsla => 'hsla(172, 70%, 27%, 0.8)',
        };
    }

    public function pattern(): string
    {
        if ($this === self::Hex || $this === self::Hexa) {
            return $this === self::Hex ? '#[0-9a-fA-F]{6}' : '#[0-9a-fA-F]{8}';
        }

        $byte = '(?:25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9]?[0-9])';
        $degrees = '(?:360(?:\.0+)?|(?:3[0-5][0-9]|[12][0-9]{2}|[1-9]?[0-9])(?:\.[0-9]+)?)';
        $percent = '(?:100(?:\.0+)?|[1-9]?[0-9](?:\.[0-9]+)?)%';
        $channels = $this === self::Rgb || $this === self::Rgba ? [$byte, $byte, $byte] : [$degrees, $percent, $percent];
        if ($this->hasAlpha()) {
            $channels[] = '(?:1(?:\.0+)?|0|0?\.[0-9]+)';
        }

        return $this->value . '\( *' . \implode(' *, *', $channels) . ' *\)';
    }
}
