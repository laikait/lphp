<?php

declare(strict_types=1);

final class DesignStyle
{
    public const PALETTE = 'assets/studio-palette.css';

    public static function palette(array $design): string
    {
        $css = '[data-studio-palette]{';
        foreach (['background'=>'#ffffff','ink'=>'#182b45','accent'=>'#3455cf'] as $key=>$fallback) {
            $value = $design[$key] ?? $fallback;
            if (!preg_match('/^#[a-f0-9]{6}$/iD', $value)) throw new InvalidArgumentException('Choose a six-digit palette color.');
            $css .= "--studio-$key:$value;";
        }
        return $css . "}\n";
    }

    public static function publishPalette(Changes $changes, array $design): array
    {
        $old=$changes->read(self::PALETTE);
        if ($old!==null && !self::isPalette($old)) throw new RuntimeException('Project palette was customized. Edit the CSS directly.');
        return [self::PALETTE=>self::palette($design)];
    }

    public static function isPalette(string $css): bool
    {
        return (bool)preg_match('/^\[data-studio-palette\]\{--studio-background:#[a-f0-9]{6};--studio-ink:#[a-f0-9]{6};--studio-accent:#[a-f0-9]{6};\}\n$/iD',$css);
    }

    private static function number(mixed $value, int $min, int $max): int
    {
        if (filter_var($value, FILTER_VALIDATE_INT) === false || $value < $min || $value > $max) {
            throw new InvalidArgumentException("Choose an integer from $min to $max.");
        }
        return (int) $value;
    }

    public static function theme(array $design, string $start): string
    {
        $theme = $design['theme'] ?? [];
        if (empty($theme['mode'])) {
            return $start;
        }
        $font = match ($theme['font'] ?? 'System') {
            'System' => 'system-ui', 'Serif' => 'Georgia,serif', 'Mono' => 'monospace',
            'Sans' => 'Arial,sans-serif', default => throw new InvalidArgumentException('Choose a theme font.'),
        };
        $size = self::number($theme['size'] ?? 16, 10, 32);
        $light = $dark = '';
        foreach (['background'=>'#121826','ink'=>'#e4ebfa','accent'=>'#92abff'] as $key=>$default) {
            $value = $theme[$key] ?? $default;
            if (!is_string($value) || !preg_match('/^#[a-f0-9]{6}$/iD', $value)) {
                throw new InvalidArgumentException('Choose a dark theme color.');
            }
            $base = $design[$key] ?? ['background'=>'#ffffff','ink'=>'#182b45','accent'=>'#3455cf'][$key];
            $light .= "--studio-$key:$base;";
            $dark .= "--studio-$key:$value;";
        }
        $scope = '.theme-' . substr(hash('sha256', serialize($design)), 0, 16);
        $rules = match ($theme['mode']) {
            'System' => "$scope { $light } @media(prefers-color-scheme:dark) { $scope { $dark } }",
            'Dark' => "$scope { $dark }",
            'Light' => "$scope { $light }",
            'Inherit' => '',
            default => throw new InvalidArgumentException('Choose a theme mode.'),
        };
        $fontRule = $theme['mode'] === 'Inherit' ? 'font:inherit' : "font:{$size}px/1.55 $font";
        return "<style>$rules</style>" . preg_replace('/background:[^;]+;color:[^;]+;font:[^;]+;/', "background:var(--studio-background,transparent);color:var(--studio-ink,inherit);$fontRule;", str_replace(' style=', ' class="' . substr($scope, 1) . '" style=', $start));
    }

    public static function flow(array $design, string $flow): string
    {
        if ($design['flow'] === 'Grid' && !empty($design['columns'])) {
            $count = self::number($design['columns'], 1, 12);
            $flow = "display:grid;grid-template-columns:repeat($count,minmax(0,1fr))";
        }
        if (($design['flow'] ?? '') === 'Row') {
            foreach (['direction'=>['row','column','row-reverse','column-reverse'], 'wrap'=>['wrap','nowrap','wrap-reverse']] as $key=>$allowed) {
                if (empty($design[$key])) continue;
                if (!in_array($design[$key], $allowed, true)) throw new InvalidArgumentException('Choose a valid flex option.');
                $flow .= ";flex-$key:" . $design[$key];
            }
        }
        foreach (['justify'=>'justify-content','cross'=>'align-items'] as $key=>$property) {
            if (!empty($design[$key])) {
                if (!in_array($design[$key], ['start','center','end','space-between','stretch'], true)) {
                    throw new InvalidArgumentException('Invalid alignment.');
                }
                $flow .= ";$property:" . $design[$key];
            }
        }
        return $flow;
    }

    public static function layer(array $block): string
    {
        $css = !empty($block['invisible']) ? 'display:none;' : '';
        if (!empty($block['accentText'])) {
            $css .= 'color:var(--studio-accent,inherit);';
        }
        if (isset($block['x'], $block['y'])) {
            $x = self::number($block['x'], 0, 100);
            $y = self::number($block['y'], 0, 100);
            $css .= "position:absolute;left:$x%;top:$y%;max-width:calc(100% - $x%);";
        }
        if (!empty($block['duration'])) {
            $time = self::number($block['duration'], 0, 3000);
            $css .= "transition:color {$time}ms,background-color {$time}ms,transform {$time}ms,box-shadow {$time}ms;";
        }
        if (!empty($block['zoom'])) {
            $zoom = self::number($block['zoom'], 50, 150) / 100;
            $css .= "transform:scale($zoom);";
        }
        return $css;
    }

    public static function breakpoints(array $design): array
    {
        $mobile = self::number($design['mobile'] ?? 540, 240, 900);
        $tablet = self::number($design['tablet'] ?? 900, $mobile + 1, 1600);
        return ['Tablet'=>$tablet, 'Mobile'=>$mobile];
    }

    public static function height(array $design): int
    {
        return self::number($design['height'] ?? 400, 80, 2400);
    }
}
