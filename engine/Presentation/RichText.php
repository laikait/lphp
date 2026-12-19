<?php

declare(strict_types=1);

namespace App\Engine\Presentation;

/** Rebuild the subset of HTML supported by the visual editor. */
final class RichText
{
    private const BLOCKS = [
        'columns-2', 'columns-3', 'columns-4', 'column', 'note', 'warning', 'button',
        'accordion', 'tabs', 'panel', 'contents', 'page-break', 'gallery', 'slider', 'comparison',
        'equation', 'page-a4-portrait-normal', 'page-a4-portrait-narrow', 'page-a4-landscape-normal', 'page-a4-landscape-narrow', 'page-letter-portrait-normal', 'page-letter-portrait-narrow', 'page-letter-landscape-normal', 'page-letter-landscape-narrow',
        'embed', 'audio', 'video', 'attachment',
    ];

    private const TAGS = [
        'p', 'br', 'hr', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'strong', 'b', 'em', 'i', 'u',
        's', 'strike', 'sub', 'sup', 'span', 'mark', 'code', 'pre', 'blockquote', 'a',
        'ol', 'ul', 'li', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'img', 'figure', 'figcaption',
    ];

    public static function clean(string $html): string
    {
        if (\trim($html) === '') {
            return '';
        }
        $doc = new \DOMDocument();
        $source = '<!doctype html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>';
        if (!$doc->loadHTML($source, \LIBXML_NONET | \LIBXML_NOERROR | \LIBXML_NOWARNING)) {
            return '';
        }
        $body = $doc->getElementsByTagName('body')->item(0);
        $clean = $body === null ? '' : self::children($body);
        $text = \html_entity_decode(\strip_tags($clean), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return \preg_match('/[^\s\p{Z}\x{200B}]/u', $text) || \str_contains($clean, '<img ') ? $clean : '';
    }

    private static function escape(string $text): string
    {
        return \htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function children(\DOMNode $parent): string
    {
        $result = '';
        foreach ($parent->childNodes as $node) {
            if ($node instanceof \DOMText) {
                $result .= self::escape($node->data);
                continue;
            }
            if (!$node instanceof \DOMElement) {
                continue;
            }
            $tag = $node->tagName;
            if ($tag === 'div') {
                $block = $node->getAttribute('data-le');
                $content = self::children($node);
                $result .= \in_array($block, self::BLOCKS, true)
                    ? '<div data-le="' . $block . '">' . $content . '</div>' : $content;
                continue;
            }
            if (!\in_array($tag, self::TAGS, true)) {
                continue;
            }
            if ($tag === 'br' || $tag === 'hr') {
                $result .= '<' . $tag . '>';
                continue;
            }
            if ($tag === 'img') {
                $src = $node->getAttribute('src');
                if (self::local($src)) {
                    $title = $node->getAttribute('title');
                    $width = \preg_match('/^width: *([1-9][0-9]|100)%;?$/iD', \trim($node->getAttribute('style')), $match)
                        ? ' style="width: ' . $match[1] . '%"' : '';
                    $frame = $node->getAttribute('data-frame');
                    $frame = \in_array($frame, ['border', 'rounded', 'shadow', 'card'], true) ? ' data-frame="' . $frame . '"' : '';
                    $result .= '<img src="' . self::escape($src) . '" alt="' . self::escape($node->getAttribute('alt')) . '"'
                        . ($title === '' ? '' : ' title="' . self::escape($title) . '"') . $width . $frame . '>';
                }
                continue;
            }
            $attrs = '';
            if ($tag === 'sup' && \in_array($node->getAttribute('data-note'), ['footnote', 'reference'], true)) {
                $attrs = ' data-note="' . $node->getAttribute('data-note') . '"';
            }
            if (\preg_match('/^h[1-6]$/D', $tag) && \preg_match('/^\d{1,6}(?:\.\d{1,6}){0,5}$/D', $node->getAttribute('data-number'))) {
                $attrs = ' data-number="' . $node->getAttribute('data-number') . '"';
            }
            if ($tag === 'table' && \in_array($node->getAttribute('data-layout'), ['sticky', 'stack', 'both'], true)) {
                $attrs = ' data-layout="' . $node->getAttribute('data-layout') . '"';
            }
            if ($tag === 'td' || $tag === 'th') {
                if (\in_array($node->getAttribute('data-formula'), ['SUM', 'AVG', 'COUNT', 'MIN', 'MAX', 'PRODUCT', 'RANGE'], true)) {
                    $attrs .= ' data-formula="' . $node->getAttribute('data-formula') . '"';
                }
                $widths = $node->getAttribute('colwidth');
                if (\preg_match('/^[1-9][0-9]{1,3}(?:,[1-9][0-9]{1,3}){0,19}$/D', $widths)) {
                    $attrs .= ' colwidth="' . $widths . '"';
                }
            }
            if ($tag === 'a') {
                $url = $node->getAttribute('href');
                if (!self::local($url) && !\preg_match('~^https?://[^\\\\\s\x00-\x1f]+$~iD', $url)) {
                    $result .= self::children($node);
                    continue;
                }
                $attrs = ' href="' . self::escape($url) . '"';
                $tokens = \preg_split('/\s+/', \strtolower($node->getAttribute('rel'))) ?: [];
                if ($node->getAttribute('target') === '_blank') {
                    $attrs .= ' target="_blank"';
                    $tokens[] = 'noopener';
                }
                $rel = \array_intersect(['noopener', 'nofollow', 'noreferrer', 'sponsored', 'ugc'], $tokens);
                if ($rel !== []) {
                    $attrs .= ' rel="' . \implode(' ', $rel) . '"';
                }
            }
            foreach (match ($tag) {
                'th', 'td' => ['colspan', 'rowspan'],
                'ol' => ['start'],
                default => [],
            } as $name) {
                $value = $node->getAttribute($name);
                if (\preg_match('/^[1-9][0-9]{0,2}$/D', $value)) {
                    $attrs .= ' ' . $name . '="' . $value . '"';
                }
            }
            $style = self::style($node->getAttribute('style'), $tag);
            if ($tag === 'figure') {
                $source = $node->getAttribute('style');
                if (\preg_match('/(?:^|;)\s*float:\s*(left|right)\s*(?:;|$)/i', $source, $side)
                    && \preg_match('/(?:^|;)\s*width:\s*([1-8][0-9])%\s*(?:;|$)/i', $source, $width)) {
                    $placement = \strtolower($side[1]);
                    $margin = $placement === 'left' ? '0 1rem 1rem 0' : '0 0 1rem 1rem';
                    $style = 'float: ' . $placement . '; width: ' . $width[1] . '%; margin: ' . $margin;
                }
            }
            if ($style !== '') {
                $attrs .= ' style="' . $style . '"';
            }
            $result .= '<' . $tag . $attrs . '>' . self::children($node) . '</' . $tag . '>';
        }
        return $result;
    }

    private static function local(string $url): bool
    {
        return (bool) \preg_match('~^/(?!/)[^\\\\\x00-\x20]+$~D', $url);
    }

    private static function style(string $source, string $tag): string
    {
        $styles = [];
        foreach (\explode(';', $source) as $declaration) {
            $rule = \trim($declaration);
            if (\preg_match('/^(?:font-family: *(?:Arial|Georgia|Verdana|Tahoma|Garamond|monospace|serif|system-ui)|letter-spacing: *(?:-1|[0-5])px|line-height: *(?:1|1\.25|1\.5|1\.75|2|2\.5)|margin-bottom: *(?:0|4|8|12|16|24|32)px)$/iD', $rule)) {
                $styles[] = $rule;
            }
            if (($tag === 'th' || $tag === 'td') && \preg_match('/^(?:vertical-align: *(?:top|middle|bottom)|padding: *(?:4|8|12|16|24)px|border: *[0-5]px (?:solid|dashed|dotted|double) (?:#[a-f0-9]{6}|rgb\([0-9]{1,3}, *[0-9]{1,3}, *[0-9]{1,3}\)))$/iD', $rule)) {
                $styles[] = $rule;
            }
            if (\preg_match('/^(?:p|h[1-6]|ul|ol)$/D', $tag)
                && \preg_match('/^margin-inline-start: *(?:2|4|6|8|10|12)rem$/iD', $rule)) {
                $styles[] = $rule;
            }
            if (\preg_match('/^(?:text-align: *(?:left|center|right|justify)|(?:background-)?color: *(?:#[0-9a-f]{6}|rgb\([0-9]{1,3}, *[0-9]{1,3}, *[0-9]{1,3}\))|font-size: *(?:[89]|[1-9][0-9]|1[01][0-9]|120)px)$/iD', $rule)) {
                $styles[] = $rule;
            }
        }
        return \implode('; ', $styles);
    }
}
