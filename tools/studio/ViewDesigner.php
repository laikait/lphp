<?php

declare(strict_types=1);

require_once __DIR__ . '/DesignStyle.php';
require_once __DIR__ . '/Registry.php';

/** Compile structured blocks into an LPHP PHP or Twig view. Never execute project templates for preview. */
final class ViewDesigner
{
    public static function engine(string $engine): string
    {
        if (!in_array($engine, ['php', 'twig'], true)) {
            throw new InvalidArgumentException('Select PHP or Twig.');
        }
        return $engine;
    }

    public static function syncInstances(Changes $changes, array $input, ViewLibrary $library): array
    {
        $instance = $input['instance'];
        if (!in_array($instance['type'] ?? '', ['Component','Require'], true) || empty($instance['reference'])) {
            throw new InvalidArgumentException('Choose a linked component or include.');
        }
        $visit = static function (array &$blocks) use (&$visit, $instance): void {
            foreach ($blocks as &$block) {
                if (!empty($block['locked'])) continue;
                if ($block['type'] === $instance['type'] && ($block['reference'] ?? '') === $instance['reference']) {
                    foreach (['constants','slots','props','variant','style'] as $key) {
                        if (array_key_exists($key, $instance)) $block[$key] = $instance[$key];
                        else unset($block[$key]);
                    }
                }
                if (!empty($block['children'])) $visit($block['children']);
            }
        };
        $files = [];
        $module = $input['module'];
        foreach ($library->catalog()['views'] as $view) {
            if (!$view['editable'] || $view['module'] !== $module) continue;
            $name = $view['name'];
            $base = ($module === ViewLibrary::PROJECT ? '' : 'Templates/') . $name;
            $meta = $changes->read("$base.studio.json");
            $previous = Registry::blueprint(json_decode($meta, true, 32, JSON_THROW_ON_ERROR));
            $design = $previous['design'];
            $visit($design['blocks']);
            if ($design === $previous['design']) continue;
            $revision = hash('sha256', $meta);
            $files += self::plan($changes, compact('module','name','revision','design'), clone $library);
        }
        if (!$files) throw new InvalidArgumentException('No unlocked instances need updating in this scope.');
        return $files;
    }

    public static function plan(Changes $changes, array $input, ViewLibrary $library, bool $compare = false): array
    {
        $name = ViewLibrary::name($input['name']);
        $base = ($input['module'] === ViewLibrary::PROJECT ? '' : 'Templates/') . $name;
        $layout = "$base.studio.json";
        $meta = $changes->read($layout);
        $previous = Registry::blueprint(json_decode($meta ?? '{}', true, 32, JSON_THROW_ON_ERROR));
        $old = self::engine($previous['engine'] ?? 'php');
        $engine = self::engine($input['engine'] ?? $old);
        foreach (['php','twig','html.twig','phtml'] as $ext) {
            if ($ext !== $old && $changes->read("$base.$ext") !== null) {
                throw new RuntimeException("A view already exists at $base.$ext.");
            }
        }
        $view = $changes->read("$base.$old");
        $files = [];
        $merge = $input['merge'] ?? null;
        $stack = [$input['module'] . '/' . $base];
        if ($meta !== null || $view !== null) {
            if ($meta === null || $view === null || ($input['revision'] ?? '') !== hash('sha256', $meta)) {
                throw new RuntimeException('This view exists or changed outside the designer. Reopen its layout or save under another name.');
            }
            $diskHash = hash('sha256', $view);
            $custom = ($previous['hash'] ?? '') !== $diskHash;
            if ($compare && !$custom && empty($input['editSource'])) {
                return ['custom' => false];
            }
            if (($custom || $compare || $merge !== null) && $engine !== $old) {
                throw new RuntimeException('This view changed outside the designer. Merge in the original engine or convert a copy.');
            }
            if ($compare) {
                try {
                    $original = self::source($previous['design'], clone $library, $stack, $engine);
                } catch (InvalidArgumentException|RuntimeException) {
                    $original = null;
                }
                // An older compiler or changed dependency may produce different bytes.
                $verified = $original !== null && hash('sha256', $original) === ($previous['hash'] ?? '');
                return [
                    'custom' => $custom, 'path' => "$base.$old", 'diskHash' => $diskHash,
                    'original' => $verified ? $original : null, 'disk' => $view,
                    'generated' => self::source($input['design'], $library, $stack, $engine),
                ];
            }
            if ($custom && $merge === null) {
                throw new RuntimeException('This view changed outside the designer. Review the custom source or save under another name.');
            }
            if ($merge !== null && (($merge['diskHash'] ?? '') !== $diskHash
                || !is_string($merge['text'] ?? null) || trim($merge['text']) === '')) {
                throw new RuntimeException('The source changed or the merge is empty. Review the current file again.');
            }
            if ($engine !== $old) {
                $files["$base.$old"] = null;
            }
        } elseif ($compare || $merge !== null || !empty($input['revision'])) {
            throw new RuntimeException('The original view is missing. Reopen it or use Copy design.');
        }
        $design = $input['design'];
        $output = self::source($design, $library, $stack, $engine);
        // Keep the compiler digest so the next edit still detects handwritten source.
        $metadata = ['schemaVersion'=>Registry::VERSION,'format' => 1, 'engine' => $engine, 'hash' => hash('sha256', $output), 'design' => $design];
        return ["$base.$engine" => $merge['text'] ?? $output, $layout => json_encode($metadata, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"] + $files;
    }

    public static function source(array $design, ViewLibrary $library, array $stack, string $engine): string
    {
        $output = $engine === 'php' ? "<?php\n\ndeclare(strict_types=1);\n\n?>\n" : '';
        $output .= self::render($design, null, $library, $stack, $engine === 'twig');
        return $output;
    }

    /** Locate editable text using compiler output. Never interpret pasted code. */
    public static function syncText(array $input, ViewLibrary $library): array
    {
        $engine = self::engine($input['engine']);
        $source = $input['text'];
        $design = $input['design'];
        $stack = [$input['module'] . '/' . ($input['module'] === ViewLibrary::PROJECT ? '' : 'Templates/') . ViewLibrary::name($input['name'])];
        if (!is_string($source) || strlen($source) > 512000) {
            throw new InvalidArgumentException('Use up to 500 KiB of template source.');
        }
        $marked = $design;
        $targets = [];
        $prefix = 'STUDIO' . bin2hex(random_bytes(12)) . '_';
        $visit = static function (array &$blocks, int $depth) use (&$visit, $prefix, &$targets): void {
            if ($depth > 6) {
                throw new InvalidArgumentException('Check the nesting of the template.');
            }
            foreach ($blocks as &$block) {
                $type = $block['type'];
                if ($type === 'Container') {
                    $visit($block['children'], $depth + 1);
                }
                if (!in_array($type, ['Title','Heading','Text','Quote','Metric','Badge','Callout','Columns','Image','Link','Event'], true)) {
                    continue;
                }
                foreach ($type === 'Columns' ? ['text','right'] : ['text'] as $key) {
                    if (isset($block[$key])) {
                        $token = $prefix . count($targets) . '_END';
                        $targets[$token] = $block[$key];
                        $block[$key] = $token;
                    }
                }
            }
        };
        $visit($marked['blocks'], 0);
        $skeleton = self::source($marked, clone $library, $stack, $engine);
        $parts = preg_split('/(' . $prefix . '[0-9]+_END)/', $skeleton, -1, PREG_SPLIT_DELIM_CAPTURE);
        $message = 'Only text and existing bindings can sync to layers. Keep structure and code edits with Review merged template.';
        if (!$targets || !str_starts_with($source, $parts[0])) {
            throw new InvalidArgumentException($message);
        }
        $offset = strlen($parts[0]);
        $replacements = [];
        for ($i = 1; $i < count($parts); $i += 2) {
            $token = $parts[$i];
            $anchor = $parts[$i + 1];
            $end = $anchor === '' ? strlen($source) : strpos($source, $anchor, $offset);
            if ($end === false) {
                throw new InvalidArgumentException($message);
            }
            $value = substr($source, $offset, $end - $offset);
            $offset = $end + strlen($anchor);
            $bindings = [];
            preg_match_all('/\{\{\s*[a-z][a-zA-Z0-9_.]*\s*\}\}/', $targets[$token], $matches);
            foreach ($matches[0] as $binding) {
                $bindings[self::text($binding, null, $engine === 'twig')] = $binding;
            }
            $replacements[$token] = html_entity_decode(strtr($value, $bindings), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        array_walk_recursive($marked, static function (&$value) use ($replacements) {
            if (is_string($value) && isset($replacements[$value])) {
                $value = $replacements[$value];
            }
        });
        if (self::source($marked, $library, $stack, $engine) !== $source) {
            throw new InvalidArgumentException($message);
        }
        return ['design' => $marked];
    }

    public static function recordSummary(array $columns): array
    {
        if (!$columns || count($columns) > 12) {
            throw new InvalidArgumentException('Choose between 1 and 12 fields marked Show in list for a summary.');
        }
        return ['partial' => true, 'density' => 'Compact', 'accent' => '#3455cf', 'blocks' => [
            ['type' => 'Badge', 'text' => 'Page {{page}} · {{count}} records'],
            ['type' => 'Table', 'text' => implode(', ', $columns)],
        ]];
    }

    /** Build the entry view and its shared partials as a single reviewed change. */
    public static function templateSet(Changes $changes, array $input, ViewLibrary $library): array
    {
        $folder = ViewLibrary::name($input['folder']);
        $title = trim($input['title']);
        if ($title === '' || strlen($title) > 120) {
            throw new InvalidArgumentException('Enter a site title up to 120 bytes.');
        }
        $styles = array_intersect_key($input['design'], array_flip(['accent', 'density', 'background', 'ink', 'width']));
        $files = [];
        foreach ([
            'header' => [['type' => 'Heading', 'text' => $title], ['type' => 'Divider']],
            'footer' => [['type' => 'Divider'], ['type' => 'Text', 'text' => '© ' . $title, 'align' => 'center']],
        ] as $key => $blocks) {
            $name = "$folder/components/$key";
            $design = $styles + ['kind' => ucfirst($key), 'partial' => true, 'blocks' => $blocks];
            $files += self::plan($changes, ['module' => ViewLibrary::PROJECT, 'engine' => $input['engine'] ?? 'php', 'name' => $name, 'design' => $design], $library);
            $library->stagePartial($name, $design);
        }
        $name = "$folder/layout";
        $layout = $styles + ['kind' => 'Layout', 'header' => "$folder/components/header",
            'footer' => "$folder/components/footer", 'blocks' => [['type' => 'Block', 'name' => 'content']]];
        $files += self::plan($changes, ['module' => ViewLibrary::PROJECT, 'engine' => $input['engine'] ?? 'php', 'name' => $name, 'design' => $layout], $library);
        $library->stagePartial($name, $layout);
        $page = $input['design'];
        if (($page['kind'] ?? 'Page') !== 'Page' || !empty($page['extends'])) {
            throw new InvalidArgumentException('Start a template set from a standalone page.');
        }
        $page['extends'] = $name;
        $page['partial'] = true;
        return $files + self::plan($changes, ['module' => ViewLibrary::PROJECT, 'engine' => $input['engine'] ?? 'php', 'name' => "$folder/home", 'design' => $page], $library);
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function text(string $text, ?array $sample, bool $twig, string $transform = ''): string
    {
        $function = match ($transform) {
            '' => null,'upper' => 'mb_strtoupper','lower' => 'mb_strtolower','trim' => 'trim',
            default => throw new InvalidArgumentException('Choose a supported text transformation.'),
        };
        if ($twig) {
            // Only recognized bindings become Twig. All other braces are literal content.
            $parts = preg_split('/\{\{\s*([a-z][a-zA-Z0-9_]*(?:\.[a-zA-Z0-9_]+)*)\s*\}\}/', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
            $out = '';
            foreach ($parts as $i => $part) {
                if ($i % 2) {
                    $expr = self::binding($part, null, true) . " ?? ''";
                    $out .= '{{ ' . ($function ? "($expr)|$transform" : $expr) . ' }}';
                } else {
                    $out .= str_replace('{', '&#123;', self::escape($part));
                }
            }
            return $out;
        }
        return preg_replace_callback('/\{\{\s*([a-z][a-zA-Z0-9_]*(?:\.[a-zA-Z0-9_]+)*)\s*\}\}/', static function ($match) use ($sample, $function) {
            $expr = self::binding($match[1], $sample);
            if ($sample !== null) {
                return self::escape(is_scalar($expr) ? ($function ? $function((string) $expr) : (string) $expr) : $match[0]);
            }
            if ($function) {
                return '<?= $e(' . $function . "((string) (" . $expr . " ?? ''))) ?>";
            }
            return '<?= $e((string) (' . $expr . ' ?? \'\')) ?>';
        }, self::escape($text));
    }

    private static function binding(string $key, ?array $sample, bool $twig = false): mixed
    {
        if (!preg_match('/^[a-z][a-zA-Z0-9_]*(?:\.[a-zA-Z0-9_]+)*$/D', $key)) {
            throw new InvalidArgumentException('Use a data key like customer.name.');
        }
        $keys = explode('.', $key);
        if ($sample === null) {
            $first = array_shift($keys);
            $expr = $twig ? (in_array($first, ['item','studioItem'], true) ? $first : "view.data()['$first']") : '$' . $first;
            foreach ($keys as $part) {
                $expr .= "['$part']";
            }
            return $expr;
        }
        foreach ($keys as $part) {
            $sample = is_array($sample) ? ($sample[$part] ?? null) : null;
        }
        return $sample;
    }

    private static function component(array $block, ?array $sample, ViewLibrary $library, array $stack, bool $twig): string
    {
        $ref = $block['reference'] ?? '';
        if ($ref === '') {
            throw new InvalidArgumentException('Select a template or component.');
        }
        $map = trim($block['props'] ?? '');
        $data = $map === '' ? $sample : [];
        $args = [];
        if ($map !== '') {
            foreach (explode(',', $map) as $pair) {
                [$key, $source] = array_map('trim', explode('=', $pair, 2)) + [1 => ''];
                if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_]*$/D', $key)) {
                    throw new InvalidArgumentException('Map component properties like title=customer.name.');
                }
                $value = self::binding($source, $sample, $twig);
                $data[$key] = $value;
                if ($sample === null) {
                    $args[] = $twig ? "'$key': ($value ?? null)" : "'$key' => ($value ?? null)";
                }
            }
        }
        $constants = $block['constants'] ?? [];
        if (!array_is_list($constants) || count($constants)>24) {
            throw new InvalidArgumentException('Use at most 24 fixed properties.');
        }
        if ($constants && $map === '') {
            $data = [];
            $map = 'fixed';
        }
        foreach ($constants as $property) {
            $key = $property['name'];
            $raw = $property['value'];
            if (!preg_match('/^[a-z][a-zA-Z0-9_]*$/D',$key) || array_key_exists($key,$data) || !is_string($raw)) {
                throw new InvalidArgumentException('Choose unique property names starting with a lowercase letter.');
            }
            $value = match (true) {
                $property['type']==='Text' && strlen($raw)<=1024 && !str_contains($raw,"\0") => $raw,
                $property['type']==='Integer' && filter_var($raw,FILTER_VALIDATE_INT)!==false => (int)$raw,
                $property['type']==='Number' && is_numeric($raw) && is_finite((float)$raw) => (float)$raw,
                $property['type']==='Boolean' && in_array($raw,['true','false'],true) => $raw==='true',
                default => throw new InvalidArgumentException("Check the fixed property $key."),
            };
            $data[$key]=$value;
            $literal=var_export($value,true);
            $args[] = $twig ? "'$key': $literal" : "'$key' => $literal";
        }
        if (!empty($block['slots'])) {
            $regions = $bindings = [];
            foreach ($block['slots'] as $name=>$target) {
                self::region($name);
                $regions[$name] = $library->includeView($target,$sample,$stack);
                $bindings[] = $twig ? "'$name': view.render('$target', view.data())"
                    : "'$name' => \$view->render('$target', \$view->data())";
            }
            $html = $library->includeView($ref,$sample===null ? null : $data,$stack,$regions);
            if ($sample!==null) return $html;
            $slots = implode(', ', $bindings);
            $values = implode(', ', $args);
            if ($twig) {
                $owner = $map==='' ? 'view' : "view.withData({ $values })";
                return "{{ $owner.extend('$ref', { $slots })|raw }}";
            }
            $owner = $map==='' ? '$view' : "\$view->withData([$values])";
            return "<?= {$owner}->extend('$ref', [$slots]) ?>";
        }
        $html = $library->includeView($ref, $sample === null ? null : $data, $stack);
        if ($sample !== null) {
            return $html;
        }
        if ($twig) {
            $params = $map === '' ? 'view.data()' : '{' . implode(', ', $args) . '}';
            return "{{ view.render('$ref', $params)|raw }}";
        }
        $params = $map === '' ? '$view->data()' : '[' . implode(', ', $args) . ']';
        return '<?= $view->render(' . var_export($ref, true) . ', ' . $params . ') ?>';
    }

    private static function listing(array $block, ?array $sample, bool $twig): string
    {
        $items = self::binding($block['source'] ?? 'rows', $sample, $twig);
        if ($twig) {
            $body = "{% for item in ($items ?? []) %}<li>" . self::text($block['text'], null, true) . '</li>{% endfor %}';
        } elseif ($sample === null) {
            $body = '<?php foreach ((' . $items . ' ?? []) as $item): ?><li>' . self::text($block['text'], null, false) . '</li><?php endforeach ?>';
        } else {
            $body = '';
            foreach (array_slice($items ?? [], 0, 20) as $item) {
                $body .= '<li>' . self::text($block['text'], ['item' => $item] + $sample, false) . '</li>';
            }
        }
        return '<ul style="margin:0">' . $body . '</ul>';
    }

    private static function region(string $name): string
    {
        if (!preg_match('/^[a-z][a-zA-Z0-9_]{0,47}$/D', $name)) {
            throw new InvalidArgumentException('Name each block with a lowercase initial, letters, digits and underscores.');
        }
        return $name;
    }

    private static function extend(string $layout, array $groups, ?array $sample, ViewLibrary $library, array $stack, bool $twig): string
    {
        $preview = $library->includeView($layout, $sample, $stack, $groups);
        if ($sample !== null) {
            return $preview;
        }
        return self::compose($layout, $groups, $twig);
    }

    public static function compose(string $layout, array $groups, bool $twig): string
    {
        ViewLibrary::name(preg_replace('~^@[a-zA-Z0-9_]+/~', '', $layout));
        $code = '';
        $args = [];
        foreach ($groups as $name => $html) {
            $var = "__studio_$name";
            if ($twig) {
                $code .= "{% set $var %}$html{% endset %}\n";
                $args[] = "'$name': $var";
            } else {
                $code .= "<?php ob_start(); try { ?>$html<?php \$$var = ob_get_contents(); } finally { ob_end_clean(); } ?>\n";
                $args[] = "'$name' => \$$var";
            }
        }
        $params = implode(', ', $args);
        return $code . ($twig ? "{{ view.extend('$layout', { $params })|raw }}"
            : "<?= \$view->extend('$layout', [$params]) ?>");
    }

    /** Validate the whole tree before generating any nested markup. */
    private static function countLayers(array $blocks, int $depth = 0): int
    {
        if (!array_is_list($blocks) || $depth > 5) {
            throw new InvalidArgumentException('Use up to five nested containers.');
        }
        $total = count($blocks);
        foreach ($blocks as $b) {
            if ($depth && $b['type'] === 'Block') {
                throw new InvalidArgumentException('Place named layout blocks at the top level.');
            }
            if ($b['type'] === 'Container') {
                if (!is_array($b['children'] ?? null)) {
                    throw new InvalidArgumentException('Containers need a children array.');
                }
                $total += self::countLayers($b['children'], $depth + 1);
            }
        }
        return $total;
    }

    private static function layerStyle(array $block): string
    {
        $css = '';
        foreach (['padding' => 100, 'radius' => 100, 'fontSize' => 96, 'span' => 100] as $key => $max) {
            $value = $block[$key] ?? '';
            if ($value === '') {
                continue;
            }
            if ((!is_int($value) && !is_string($value)) || !ctype_digit((string) $value) || (int) $value > $max || (int) $value < ($key === 'fontSize' ? 10 : 0)) {
                throw new InvalidArgumentException("Choose a valid $key up to $max.");
            }
            $css .= match ($key) {
                'padding' => "padding:{$value}px;",
                'radius' => "border-radius:{$value}px;",
                'fontSize' => "font-size:{$value}px;",
                'span' => "width:{$value}%;box-sizing:border-box;",
            };
        }
        foreach (['fill' => 'background', 'foreground' => 'color'] as $key => $prop) {
            if (!empty($block[$key])) {
                if (!preg_match('/^#[0-9a-f]{6}$/iD', $block[$key])) {
                    throw new InvalidArgumentException('Choose a six-digit layer color.');
                }
                $css .= "$prop:{$block[$key]};";
            }
        }
        foreach (['margin' => 'margin', 'tracking' => 'letter-spacing', 'border' => 'border-width'] as $key => $prop) {
            if (($block[$key] ?? '') !== '') {
                $value = is_scalar($block[$key]) ? (string) $block[$key] : '';
                if (!ctype_digit($value) || (int) $value > 100) {
                    throw new InvalidArgumentException("Choose a $key between 0 and 100.");
                }
                $css .= "$prop:{$value}px;" . ($key === 'border' ? 'border-style:solid;' : '');
            }
        }
        foreach (['weight' => ['400','500','600','700','800'], 'leading' => ['1','1.25','1.5','1.75','2'],
            'shadow' => ['none','0 4px 12px #0002','0 10px 30px #0003']] as $key => $choices) {
            $value = $block[$key] ?? '';
            if ($value !== '') {
                if (!in_array($value, $choices, true)) {
                    throw new InvalidArgumentException("Invalid $key.");
                }
                $prop = ['weight' => 'font-weight', 'leading' => 'line-height', 'shadow' => 'box-shadow'][$key];
                $css .= "$prop:$value;";
            }
        }
        foreach (['padding', 'margin'] as $property) {
            foreach (['top', 'right', 'bottom', 'left'] as $edge) {
                $value = $block[$property . ucfirst($edge)] ?? '';
                if ($value === '') {
                    continue;
                }
                if ((!is_int($value) && !is_string($value)) || !ctype_digit((string) $value) || (int) $value > 100) {
                    throw new InvalidArgumentException("Choose $property $edge between 0 and 100.");
                }
                $css .= "$property-$edge:" . (int) $value . 'px;';
            }
        }
        return $css . DesignStyle::layer($block);
    }

    private static function variants(array $block, bool $preview, array $points): array
    {
        $rules = [];
        if (!empty($block['animation'])) {
            $from = match ($block['animation']) {
                'Fade'=>'opacity:0', 'Rise'=>'opacity:0;translate:0 16px', 'Slide'=>'opacity:0;translate:-24px 0',
                default=>throw new InvalidArgumentException('Choose an entrance animation.'),
            };
            $rules[] = "@keyframes in-%layer% { from { $from } }";
            $trigger = match ($block['motionTrigger'] ?? '') {
                '', 'Load'=>'', 'Hover'=>':hover', 'Focus'=>':focus-within', 'Press'=>':active',
                default=>throw new InvalidArgumentException('Choose a motion trigger.'),
            };
            $speed = match ($block['motionSpeed'] ?? '') {
                '', 'Normal'=>420, 'Fast'=>180, 'Slow'=>800,
                default=>throw new InvalidArgumentException('Choose a motion speed.'),
            };
            $rules[] = "@media (prefers-reduced-motion:no-preference) { .%layer%$trigger { animation:in-%layer% {$speed}ms ease-out } }";
        }
        if (!empty($block['duration'])) {
            $rules[] = '@media (prefers-reduced-motion:reduce) { .%layer% { transition:none!important } }';
        }
        foreach ($points + ['Hover' => ':hover', 'Focus' => ':focus-within', 'Active' => ':active'] as $state => $target) {
            $values = $block['variants'][$state] ?? [];
            $css = self::layerStyle($values);
            if (!empty($values['hidden'])) {
                $css .= 'display:none;';
            }
            if ($css === '') {
                continue;
            }
            $css = str_replace(';', '!important;', $css);
            $selector = '.%layer%';
            if (is_int($target)) {
                $devices = array_keys(array_filter($points, static fn($width) => $width <= $target));
                $rules[] = $preview
                    ? implode(',', array_map(static fn($name) => ':host([data-device="' . $name . '"]) ' . $selector, $devices)) . " { $css }"
                    : "@media(max-width:{$target}px) { $selector { $css } }";
            } else {
                $forced = $preview ? ",$selector.chosen[data-state='$state']" : '';
                $rules[] = "$selector$target$forced { $css }";
            }
        }
        if (!$rules) {
            return ['', ''];
        }
        $css = implode("\n", $rules);
        $class = 'layer-' . substr(hash('sha256', $css), 0, 16);
        return [' class="' . $class . '"', '<style>' . str_replace('%layer%', $class, $css) . '</style>'];
    }

    private static function menu(array $block, ?array $sample, bool $twig): string
    {
        $links = $block['links'] ?? [];
        if (!$links || count($links) > 32) {
            throw new InvalidArgumentException('Add one to 32 navigation links.');
        }
        $variant=$block['navigation']??'Menu';
        $direction=$variant==='Sidebar'?'flex-direction:column;':'';
        $html = '<nav aria-label="' . str_replace('{', '&#123;', self::escape($block['label'] ?? 'Navigation')) . '" style="display:flex;flex-wrap:wrap;gap:16px;' . $direction . '">';
        foreach ($links as $link) {
            if (!preg_match('~^/(?!/)[a-zA-Z0-9./_?&=#%-]*$~D', $link['url']) || trim($link['label']) === '') {
                throw new InvalidArgumentException('Give each menu link a label and a local path.');
            }
            $item='<a href="' . self::escape($link['url']) . '">' . self::text($link['label'], $sample, $twig) . '</a>';
            $permission=$link['permission']??'';
            if ($permission!=='') {
                \App\Engine\Auth\Capability::of($permission);
                if ($sample!==null) {
                    if (empty($sample['permissions'][$permission])) continue;
                } elseif ($twig) {
                    $item="{% if view.data()['permissions']['$permission'] ?? false %}".$item.'{% endif %}';
                } else {
                    $item="<?php if (!empty(\$permissions['$permission'])): ?>".$item.'<?php endif ?>';
                }
            }
            $html.=$item;
        }
        if ($variant==='Breadcrumbs') {
            $html='<style>nav[data-trail] > a + a::before {content:"/"; margin-right:1em}</style>'.str_replace('<nav ', '<nav data-trail ', $html);
        }
        return $html . '</nav>';
    }

    private static function container(array $block, string $color, ?array $sample, ?ViewLibrary $library, array $stack, bool $twig, string $prefix, array $points): string
    {
        $inner = ['breakpoints'=>array_diff_key($points, ['Mobile'=>1,'Tablet'=>1]), 'tablet'=>$points['Tablet'], 'mobile'=>$points['Mobile'], 'blocks' => $block['children'], 'accent' => $color, 'space' => $block['space'] ?? '16', 'flow' => $block['flow'] ?? 'Grid'] + array_intersect_key($block, array_flip(['height','columns','justify','cross','direction','wrap']));
        $render = static fn(?array $data) => self::render($inner, $data, $library, $stack, $twig, [], $prefix);
        if (($block['repeat'] ?? '') === '') {
            return $render($sample);
        }
        $rows = self::binding($block['repeat'], $sample, $twig);
        if ($sample !== null) {
            $out = '';
            foreach (array_slice(is_array($rows) ? $rows : [], 0, 20) as $item) {
                $library?->consumeIteration();
                $out .= $render(['item' => $item] + $sample);
                if (strlen($out) > 2000000) {
                    throw new InvalidArgumentException('Repeated preview too large.');
                }
            }
            return $out;
        }
        $body = $render(null);
        if ($twig) {
            return "{% for item in ($rows ?? []) %}$body{% endfor %}";
        }
        $saved = '$__outer' . str_replace('.', '_', $prefix);
        return '<?php ' . $saved . ' = $item ?? null; foreach ((' . $rows . ' ?? []) as $item): ?>' . $body
            . '<?php endforeach; $item = ' . $saved . '; ?>';
    }

    private static function chart(array $block, ?array $sample, bool $twig): string
    {
        $value = self::region($block['valueKey'] ?? 'amount');
        $label = self::region($block['labelKey'] ?? 'description');
        $max = filter_var($block['max'] ?? 1000, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$max) {
            throw new InvalidArgumentException('Set a positive chart maximum.');
        }
        $items = self::binding($block['source'] ?? 'rows', $sample, $twig);
        $bar = static function (?array $row) use ($value, $label, $max, $twig): string {
            $title = self::text('{{item.' . $label . '}}', $row, $twig);
            $number = self::text('{{item.' . $value . '}}', $row, $twig);
            return "<label style=\"display:grid;grid-template-columns:1fr 2fr auto;gap:12px;align-items:center\">$title<meter style=\"width:100%\" max=\"$max\" value=\"$number\"></meter>$number</label>";
        };
        if ($sample !== null) {
            return implode('', array_map(static fn($item) => $bar(['item' => $item]), array_slice($items ?? [], 0, 30)));
        }
        return $twig ? "{% for item in ($items ?? []) %}" . $bar(null) . '{% endfor %}'
            : '<?php foreach ((' . $items . ' ?? []) as $item): ?>' . $bar(null) . '<?php endforeach ?>';
    }

    public static function render(array $design, ?array $sample = null, ?ViewLibrary $library = null, array $stack = [], bool $twig = false, array $regions = [], string $prefix = ''): string
    {
        $color = $design['accent'] ?? '#3455cf';
        $blocks = $design['blocks'] ?? [];
        if (!preg_match('/^#[0-9a-f]{6}$/iD', $color) || !is_array($blocks) || ($prefix === '' && self::countLayers($blocks) > 80)) {
            throw new InvalidArgumentException('Choose a six-digit color and up to 80 blocks.');
        }
        $points = DesignStyle::breakpoints($design);
        $gap = ($design['density'] ?? '') === 'Compact' ? 10 : 22;
        $width = $design['width'] ?? 960;
        $background = $design['background'] ?? '#ffffff';
        $ink = $design['ink'] ?? '#182b45';
        if (!in_array($width, [640, 960, 1200, 1600], true) || !preg_match('/^#[0-9a-f]{6}$/iD', $background) || !preg_match('/^#[0-9a-f]{6}$/iD', $ink)) {
            throw new InvalidArgumentException('Invalid canvas width or color.');
        }
        $kind = $design['kind'] ?? 'Page';
        $layout = $design['extends'] ?? '';
        if (!in_array($kind, ['Page', 'Layout', 'Header', 'Footer', 'Partial'], true) || ($layout !== '' && !in_array($kind, ['Page', 'Layout'], true))) {
            throw new InvalidArgumentException('Only a page or layout can extend a layout.');
        }
        $tag = match ($kind) {
            'Header' => 'header', 'Footer' => 'footer', default => 'section',
        };
        $padding = !empty($design['partial']) || $layout !== '' || $tag !== 'section' ? '0' : '5%';
        $start = "<$tag style=\"max-width:{$width}px;margin:auto;padding:$padding;background:$background;color:$ink;font:16px/1.55 system-ui;display:grid;gap:{$gap}px;grid-template-columns:minmax(0,1fr)\">\n";
        if (!empty($design['projectPalette'])) {
            $css = $library?->palette() ?? throw new RuntimeException('Choose a local project palette.');
            $asset = $twig ? "{{ view.asset().template('studio-palette.css') }}" : "<?= \$e(\$view->asset()->template('studio-palette.css')) ?>";
            $link = $sample === null ? '<link rel="stylesheet" href="' . $asset . '">' : "<style>$css</style>";
            $start = $link . str_replace(["<$tag style=", "background:$background;color:$ink;"], ["<$tag data-studio-palette style=", "background:var(--studio-background,$background);color:var(--studio-ink,$ink);"], $start);
        } else {
            if (!empty($design['tokens'])) {
                $start = str_replace('style="', 'style="' . DesignStyle::tokens($design['tokens']), $start);
            }
            $start = DesignStyle::theme($design, $start);
        }
        if ($prefix !== '') {
            $space = $design['space'] ?? '16';
            if (!in_array((string) $space, ['0','8','16','24','32','48'], true)) {
                throw new InvalidArgumentException('Choose an available gap.');
            }
            $flow = match ($design['flow'] ?? 'Grid') {
                'Free' => 'position:relative;height:' . DesignStyle::height($design) . 'px',
                'Grid' => 'display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,220px),1fr))',
                'Row' => 'display:flex;flex-wrap:wrap;align-items:center',
                'Stack' => 'display:grid;grid-template-columns:minmax(0,1fr)',
                default => throw new InvalidArgumentException('Choose a grid, row or stack.'),
            };
            $flow = DesignStyle::flow($design, $flow);
            $start = "<section style=\"$flow;gap:{$space}px;min-height:24px\">";
        }
        $parts = $groups = $declared = [];
        $bytes = 0;
        foreach (['header', 'footer'] as $key) {
            if ($kind === 'Layout' && !empty($design[$key])) {
                $parts[$key] = self::component(['reference' => $design[$key]], $sample, $library, $stack, $twig);
            }
        }
        foreach ($blocks as $i => $block) {
            $align = $block['align'] ?? 'left';
            if (!in_array($align, ['left','right','center'], true) || strlen($block['text'] ?? '') > 5000) {
                throw new InvalidArgumentException('Invalid block alignment or text over 5,000 bytes.');
            }
            $text = self::text($block['text'] ?? '', $sample, $twig, $block['transform']??'');
            $href = $block['url'] ?? '/';
            $type = $block['type'];
            if (in_array($type, ['Link','Image'], true) && !preg_match('~^/(?!/)[a-zA-Z0-9./_?&=#%-]*$~D', $href)) {
                throw new InvalidArgumentException('Use a local URL starting with / such as /invoices.');
            }
            $url = self::escape($href);
            if ($type === 'Block') {
                $name = self::region($block['name'] ?? '');
                if ($kind !== 'Layout' || isset($declared[$name])) {
                    throw new InvalidArgumentException('Named blocks belong to layouts and need unique names.');
                }
                $declared[$name] = true;
                if ($sample !== null) {
                    $text = $regions[$name] ?? ($stack || $text !== '' ? $text : "<em>Block · $name</em>");
                } elseif ($twig) {
                    $text = "{% if view.block('$name') is not null %}{{ view.block('$name')|raw }}{% else %}$text{% endif %}";
                } else {
                    $text = "<?php if (\$view->block('$name') !== null): ?><?= \$view->block('$name') ?><?php else: ?>$text<?php endif ?>";
                }
            }
            if ($type==='Event' && !preg_match('/^[a-zA-Z][a-zA-Z0-9_.-]{0,79}$/D',$block['event']??'')) {
                throw new InvalidArgumentException('Choose a component event name.');
            }
            $body = match ($type) {
                'Event' => '<button type="button" data-studio-event="'.$block['event'].'">'.$text.'</button>',
                'Block' => $text,
                'Container' => self::container($block, $color, $sample, $library, $stack, $twig, $prefix . $i . '.', $points),
                'Menu' => self::menu($block, $sample, $twig),
                'Chart' => self::chart($block, $sample, $twig),
                'Metric' => '<strong style="font-size:1.8em">' . $text . '</strong>',
                'Require', 'Component' => self::component($block, $sample, $library ?? throw new InvalidArgumentException('View library required.'), $stack, $twig),
                'List' => self::listing($block, $sample, $twig),
                'Quote' => "<blockquote style=\"margin:0;font-size:1.3em;font-style:italic\">$text</blockquote>",
                'Badge' => "<span style=\"padding:4px 10px;background:{$color}18;color:$color;border-radius:20px\">$text</span>",
                'Title' => "<h1 style=\"margin:0;font-size:2em;line-height:1.2\">$text</h1>",
                'Heading' => "<h2 style=\"margin:0;font-size:1.25em;color:$color\">$text</h2>",
                'Text' => "<p style=\"margin:0;white-space:pre-line\">$text</p>",
                'Callout' => "<div style=\"border-left:4px solid $color;background:{$color}10;padding:18px;border-radius:6px\">$text</div>",
                'Link' => "<a style=\"display:inline-block;text-decoration:none;color:white;background:$color;padding:10px 18px;border-radius:7px\" href=\"$url\">$text</a>",
                'Image' => $sample === null ? "<img style=\"max-width:100%;height:auto\" src=\"$url\" alt=\"$text\">" : "<div data-media=\"$url\" style=\"padding:32px;background:#eef2f7\">Image · $url<br>$text</div>",
                'Divider' => '<hr style="border:0;border-top:1px solid #d6deea;margin:0">',
                'Columns' => '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(180px,100%),1fr));gap:16px"><div>' . $text . '</div><div>' . self::text($block['right'] ?? '', $sample, $twig) . '</div></div>',
                'Table' => self::table($block['text'] ?? '', $sample, $twig),
                default => throw new InvalidArgumentException('Unknown template block.'),
            };
            if ($sample === null && !$twig && $prefix !== '' && in_array($type, ['List','Chart'], true)) {
                $body = '<?php $__studioParent = $item ?? null; ?>' . $body . '<?php $item = $__studioParent; ?>';
            }
            $attr = $sample === null || $stack ? '' : " data-block=\"$prefix$i\"";
            $style = match ($block['style'] ?? 'Plain') {
                'Plain' => '',
                'Card' => 'padding:18px;border:1px solid #d6deea;border-radius:12px;',
                'Tint' => "padding:18px;background:{$color}12;border-radius:12px;",
                default => throw new InvalidArgumentException('Unknown block style.'),
            };
            if (($design['flow'] ?? '') === 'Free') {
                $block += ['x'=>0, 'y'=>min(95, 10 * $i)];
            } else {
                unset($block['x'], $block['y']);
            }
            $style .= DesignStyle::variant($block['variant'] ?? '') . self::layerStyle($block);
            [$class, $responsive] = self::variants($block, $sample !== null, $points);
            $row = "$responsive<div$attr$class style=\"text-align:$align;overflow-wrap:anywhere;$style\">$body</div>\n";
            if (($block['when'] ?? '') !== '') {
                $condition = self::binding($block['when'], $sample, $twig);
                $op = $block['whenOp'] ?? 'truthy';
                $expected = $block['whenValue'] ?? '';
                if (!is_string($expected) || !preg_match('/^[a-zA-Z0-9 ._-]{0,80}$/D', $expected)) {
                    throw new InvalidArgumentException('Use a short comparison value with plain letters, digits, spaces, dots, dashes or underscores.');
                }
                $compare = match ($op) {
                    'truthy','empty' => null,
                    'equals' => '==','differs' => '!=','above' => '>','below' => '<',
                    default => throw new InvalidArgumentException('Choose a visibility comparison.'),
                };
                $numeric = in_array($op, ['above','below'], true);
                $other = $block['compareKey'] ?? '';
                if ($other !== '' && $compare !== null) {
                    $operand = self::binding($other, $sample, $twig);
                    $fallback = $numeric ? '0' : "''";
                    $literal = $sample === null ? "($operand ?? $fallback)" : null;
                    $expected = $operand ?? ($numeric ? 0 : '');
                } else {
                    if ($numeric && (!is_numeric($expected) || !is_finite((float) $expected))) {
                        throw new InvalidArgumentException('Compare against a number.');
                    }
                    $literal = $numeric ? var_export((float) $expected, true) : var_export($expected, true);
                }
                if ($sample !== null) {
                    $visible = match ($op) {
                        'truthy' => !empty($condition),'empty' => empty($condition),
                        'equals' => ($condition ?? '') == $expected,'differs' => ($condition ?? '') != $expected,
                        'above' => ($condition ?? 0) > (float) $expected,'below' => ($condition ?? 0) < (float) $expected,
                    };
                    if (!$visible) {
                        $row = '';
                    }
                } else {
                    $fallback = $numeric ? '0' : "''";
                    $test = $compare ? "($condition ?? $fallback) $compare $literal" : ($twig ? "($condition ?? false)" : "!empty($condition)");
                    if ($op === 'empty') {
                        $test = ($twig ? 'not ' : '!') . "($test)";
                    }
                    $row = $twig ? "{% if $test %}" . $row . '{% endif %}' : "<?php if ($test): ?>" . $row . '<?php endif ?>';
                }
            }
            $target = $layout === '' || $kind === 'Layout' ? 'content' : self::region($block['region'] ?? 'content');
            $groups[$target] = ($groups[$target] ?? '') . $row;
            if (($bytes += strlen($row)) > 2000000) {
                throw new InvalidArgumentException('Preview too large.');
            }
        }
        if ($kind === 'Layout' && !isset($declared['content'])) {
            throw new InvalidArgumentException('Add a named block called content to the layout.');
        }
        if ($layout !== '') {
            foreach ($groups as $key => $body) {
                $groups[$key] = $start . ($parts['header'] ?? '') . $body . ($parts['footer'] ?? '') . "</$tag>\n";
            }
            return self::extend($layout, $groups, $sample, $library, $stack, $twig);
        }
        return $start . ($parts['header'] ?? '') . ($groups['content'] ?? '') . ($parts['footer'] ?? '') . "</$tag>\n";
    }

    private static function table(string $value, ?array $sample, bool $twig): string
    {
        $columns = array_map('trim', explode(',', $value));
        if (count($columns) > 12 || array_filter($columns, static fn($key) => !preg_match('/^[a-zA-Z][a-zA-Z0-9_]*$/D', $key))) {
            throw new InvalidArgumentException('For a table enter up to 12 comma-separated column names.');
        }
        $head = $cells = '';
        foreach ($columns as $key) {
            $label = ucfirst(str_replace('_', ' ', $key));
            $head .= "<th style=\"padding:9px;background:#edf2f9\">$label</th>";
            $cells .= '<td style="padding:9px;border-bottom:1px solid #e0e6f0">' . self::text('{{studioItem.' . $key . '}}', null, $twig) . '</td>';
        }
        $body = $twig ? '{% for studioItem in (rows ?? []) %}<tr>' . $cells . '</tr>{% endfor %}'
            : '<?php foreach (($rows ?? []) as $studioItem): ?><tr>' . $cells . '</tr><?php endforeach ?>';
        if ($sample !== null) {
            $body = '';
            foreach (array_slice($sample['rows'] ?? [], 0, 20) as $row) {
                $body .= '<tr>';
                foreach ($columns as $key) {
                    $body .= '<td style="padding:9px;border-bottom:1px solid #e0e6f0">' . self::escape((string) ($row[$key] ?? '—')) . '</td>';
                }
                $body .= '</tr>';
            }
        }
        return '<div style="overflow:auto"><table style="width:100%;border-collapse:collapse;text-align:left"><thead><tr>' . $head . '</tr></thead><tbody>' . $body . '</tbody></table></div>';
    }
}
