<?php

declare(strict_types=1);

final class DesignStyle
{
    public const PALETTE = 'assets/studio-palette.css';

    public static function tokens(array $tokens): string
    {
        $css = '';
        foreach (['surface'=>'#eef2ff', 'contrast'=>'#1e3154'] as $key => $fallback) {
            $value = $tokens[$key] ?? $fallback;
            if (!is_string($value) || !preg_match('/^#[a-f0-9]{6}$/iD', $value)) {
                throw new InvalidArgumentException('Choose a six-digit token color.');
            }
            $css .= "--studio-$key:$value;";
        }
        foreach (['brand','onBrand'] as $key) {
            if (!isset($tokens[$key])) continue;
            if (!is_string($tokens[$key]) || !preg_match('/^#[a-f0-9]{6}$/iD', $tokens[$key])) {
                throw new InvalidArgumentException('Choose a six-digit brand color.');
            }
            $css .= "--studio-$key:" . $tokens[$key] . ';';
        }
        foreach (['spacing'=>[20,0,100], 'radius'=>[12,0,100], 'display'=>[24,10,96], 'body'=>[16,10,48]] as $key => [$default,$min,$max]) {
            $value = self::number($tokens[$key] ?? $default, $min, $max);
            $css .= "--studio-$key:{$value}px;";
        }
        return $css;
    }

    public static function variant(string $variant): string
    {
        $panel = 'padding:var(--studio-spacing,20px);border-radius:var(--studio-radius,12px);';
        return match ($variant) {
            '' => '',
            'Brand' => $panel . 'background:var(--studio-brand,#3152cc);color:var(--studio-onBrand,#ffffff);',
            'Outline' => $panel . 'border:2px solid var(--studio-brand,#3152cc);',
            'Surface' => $panel . 'background:var(--studio-surface,#eef2ff);color:var(--studio-contrast,#1e3154);',
            'Panel' => $panel . 'border:1px solid var(--studio-surface,#eef2ff);box-shadow:0 4px 18px #11223312;',
            'Display' => 'font-size:var(--studio-display,24px);font-weight:700;line-height:1.25;',
            'Body' => 'font-size:var(--studio-body,16px);line-height:1.55;',
            default => throw new InvalidArgumentException('Choose a supported design variant.'),
        };
    }

    public static function palette(array $design): string
    {
        if (!empty($design['tokens']) && empty($design['theme']['mode'])) {
            $design['theme']['mode'] = 'Light';
        }
        $css = '[data-studio-palette]{';
        if (!empty($design['tokens'])) {
            $css .= self::tokens($design['tokens']);
        }
        foreach (['background'=>'#ffffff','ink'=>'#182b45','accent'=>'#3455cf'] as $key=>$fallback) {
            $value = $design[$key] ?? $fallback;
            if (!preg_match('/^#[a-f0-9]{6}$/iD', $value)) throw new InvalidArgumentException('Choose a six-digit palette color.');
            $css .= "--studio-$key:$value;";
        }
        $css .= "}\n";
        if (empty($design['theme']['mode'])) return $css;
        $theme = $design['theme'];
        $mode = $theme['mode'];
        self::theme($design,'<section style="">');
        $font = match ($theme['font'] ?? 'System') {
            'Serif'=>'Georgia,serif', 'Mono'=>'monospace','Sans'=>'Arial,sans-serif',default=>'system-ui',
        };
        $size = self::number($theme['size'] ?? 16,10,32);
        $gap = ($design['density'] ?? '') === 'Compact' ? 10 : 22;
        $css .= "[data-studio-palette]{font:{$size}px/1.55 $font!important;gap:{$gap}px!important;}\n";
        if (in_array($mode,['System','Dark'],true)) {
            $dark='[data-studio-palette]{';
            foreach (['background'=>'#121826','ink'=>'#e4ebfa','accent'=>'#92abff'] as $key=>$fallback) {
                $dark .= "--studio-$key:".($theme[$key]??$fallback).';';
            }
            $dark.='}';
            $css.=($mode==='Dark'?$dark:'@media(prefers-color-scheme:dark){'.$dark.'}')."\n";
        }
        $settings=array_intersect_key($design,array_flip(['background','ink','accent','theme','density','tokens']));
        return $css.'/* studio '.base64_encode(json_encode($settings,JSON_THROW_ON_ERROR))." */\n";
    }

    public static function publishPalette(Changes $changes, array $design): array
    {
        $old=$changes->read(self::PALETTE);
        if ($old!==null && !self::isPalette($old)) throw new RuntimeException('Project palette was customized. Edit the CSS directly.');
        return [self::PALETTE=>self::palette($design)];
    }

    public static function isPalette(string $css): bool
    {
        if (preg_match('~\x2f\* studio ([A-Za-z0-9+/=]+) \*\x2f\n$~D',$css,$m)) {
            $saved=json_decode(base64_decode($m[1]),true);
            return is_array($saved) && self::palette($saved)===$css;
        }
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
        foreach (['opacity' => ['100','90','75','50','25'],'overflow' => ['visible','hidden','auto'],'borderStyle' => ['solid','dashed','dotted','double']] as $key => $options) {
            $value = $block[$key] ?? '';
            if ($value === '') {
                continue;
            }
            if (!in_array($value, $options, true)) {
                throw new InvalidArgumentException("Invalid $key style.");
            }
            $css .= match ($key) {
                'opacity' => 'opacity:' . ((int) $value / 100) . ';',
                'overflow' => "overflow:$value;",
                'borderStyle' => "border-style:$value;",
            };
        }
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
        $points = ['Tablet'=>$tablet, 'Mobile'=>$mobile];
        foreach ($design['breakpoints'] ?? [] as $name => $value) {
            $width = self::number($value, 240, 2560);
            if (!is_string($name) || !preg_match('/^[A-Z][a-zA-Z0-9]{0,19}$/D', $name)
                || isset($points[$name]) || in_array($name, ['Base','Desktop','Focus','Hover','Active'], true)
                || in_array($width, $points, true) || count($points) >= 8) {
                throw new InvalidArgumentException('Use up to six extra breakpoints with unique names and widths.');
            }
            $points[$name] = $width;
        }
        arsort($points);
        return $points;
    }

    public static function height(array $design): int
    {
        return self::number($design['height'] ?? 400, 80, 2400);
    }
}
