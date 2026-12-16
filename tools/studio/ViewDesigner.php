<?php

declare(strict_types=1);

/** Compile structured blocks into an ordinary LPHP PHP view. Never execute project templates for preview. */
final class ViewDesigner
{
    public static function plan(Changes $changes, array $input): array
    {
        $name = $input['name'];
        if (!preg_match('~^[a-zA-Z][a-zA-Z0-9_-]{0,63}$~D', $name)) {
            throw new InvalidArgumentException('Choose a view name such as invoice_summary.');
        }
        $path = "Templates/$name.php";
        $layout = "Templates/$name.studio.json";
        $meta = $changes->read($layout);
        $view = $changes->read($path);
        if ($meta !== null || $view !== null) {
            $previous = json_decode($meta ?? '{}', true, 32, JSON_THROW_ON_ERROR);
            if ($meta === null || $view === null || ($input['revision'] ?? '') !== hash('sha256', $meta)
                || ($previous['hash'] ?? '') !== hash('sha256', $view)) {
                throw new RuntimeException('This view exists or changed outside the designer. Reopen its layout or save under another name.');
            }
        }
        $design = $input['design'];
        $output = "<?php\n\ndeclare(strict_types=1);\n\n?>\n" . self::render($design);
        return [$path => $output, $layout => json_encode(['format' => 1,'hash' => hash('sha256', $output),'design' => $design], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"];
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function text(string $text, ?array $sample): string
    {
        return preg_replace_callback('/\{\{\s*([a-z][a-zA-Z0-9_]*(?:\.[a-zA-Z0-9_]+)*)\s*\}\}/', static function ($match) use ($sample) {
            $keys = explode('.', $match[1]);
            if ($sample !== null) {
                $value = $sample;
                foreach ($keys as $key) {
                    $value = is_array($value) ? ($value[$key] ?? null) : null;
                }
                return self::escape(is_scalar($value) ? (string) $value : $match[0]);
            }
            $expr = '$' . array_shift($keys);
            foreach ($keys as $key) {
                $expr .= "['$key']";
            }
            return '<?= $e((string) (' . $expr . ' ?? \'\')) ?>';
        }, self::escape($text));
    }

    public static function render(array $design, ?array $sample = null): string
    {
        $color = $design['accent'] ?? '#3455cf';
        $blocks = $design['blocks'] ?? [];
        if (!preg_match('/^#[0-9a-f]{6}$/iD', $color) || !is_array($blocks) || !array_is_list($blocks) || count($blocks) > 80) {
            throw new InvalidArgumentException('Choose a six-digit color and up to 80 blocks.');
        }
        $gap = ($design['density'] ?? '') === 'Compact' ? 10 : 22;
        $html = "<section style=\"max-width:960px;margin:auto;padding:5%;background:#fff;color:#182b45;font:16px/1.55 system-ui;display:grid;gap:{$gap}px;grid-template-columns:minmax(0,1fr)\">\n";
        foreach ($blocks as $i => $block) {
            $align = $block['align'] ?? 'left';
            if (!in_array($align, ['left','right','center'], true) || strlen($block['text'] ?? '') > 5000) {
                throw new InvalidArgumentException('Invalid block alignment or text over 5,000 bytes.');
            }
            $text = self::text($block['text'] ?? '', $sample);
            $href = $block['url'] ?? '/';
            $type = $block['type'];
            if (in_array($type, ['Link','Image'], true) && !preg_match('~^/(?!/)[a-zA-Z0-9./_?&=#%-]*$~D', $href)) {
                throw new InvalidArgumentException('Use a local URL starting with / such as /invoices.');
            }
            $url = self::escape($href);
            $body = match ($type) {
                'Title' => "<h1 style=\"margin:0;font-size:2em;line-height:1.2\">$text</h1>",
                'Heading' => "<h2 style=\"margin:0;font-size:1.25em;color:$color\">$text</h2>",
                'Text' => "<p style=\"margin:0;white-space:pre-line\">$text</p>",
                'Callout' => "<div style=\"border-left:4px solid $color;background:{$color}10;padding:18px;border-radius:6px\">$text</div>",
                'Link' => "<a style=\"display:inline-block;text-decoration:none;color:white;background:$color;padding:10px 18px;border-radius:7px\" href=\"$url\">$text</a>",
                'Image' => $sample === null ? "<img style=\"max-width:100%;height:auto\" src=\"$url\" alt=\"$text\">" : "<div style=\"padding:32px;background:#eef2f7\">Image · $url<br>$text</div>",
                'Divider' => '<hr style="border:0;border-top:1px solid #d6deea;margin:0">',
                'Columns' => '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(180px,100%),1fr));gap:16px"><div>' . $text . '</div><div>' . self::text($block['right'] ?? '', $sample) . '</div></div>',
                'Table' => self::table($block['text'] ?? '', $sample),
                default => throw new InvalidArgumentException('Unknown template block.'),
            };
            $attr = $sample === null ? '' : " data-block=\"$i\"";
            $html .= "<div$attr style=\"text-align:$align;overflow-wrap:anywhere\">$body</div>\n";
        }
        return $html . "</section>\n";
    }

    private static function table(string $value, ?array $sample): string
    {
        $columns = array_map('trim', explode(',', $value));
        if (count($columns) > 12 || array_filter($columns, static fn($key) => !preg_match('/^[a-zA-Z][a-zA-Z0-9_]*$/D', $key))) {
            throw new InvalidArgumentException('For a table enter up to 12 comma-separated column names.');
        }
        $head = $cells = '';
        foreach ($columns as $key) {
            $label = ucfirst(str_replace('_', ' ', $key));
            $head .= "<th style=\"padding:9px;background:#edf2f9\">$label</th>";
            $cells .= '<td style="padding:9px;border-bottom:1px solid #e0e6f0">' . self::text('{{studioItem.' . $key . '}}', null) . '</td>';
        }
        $body = '<?php foreach (($rows ?? []) as $studioItem): ?><tr>' . $cells . '</tr><?php endforeach ?>';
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
