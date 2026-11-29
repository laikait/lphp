<?php

declare(strict_types=1);

namespace App\Modules\Icons;

/** @internal Validates source SVG and serializes only supported static artwork. */
final class SvgIcon
{
    private const NS = 'http://www.w3.org/2000/svg';
    private const ID_PREFIX = '__LPHP_ICON_ID__';
    private const ELEMENTS = [
        'g', 'path', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'rect', 'defs', 'use',
        'clipPath', 'mask', 'linearGradient', 'radialGradient', 'stop', 'pattern', 'marker', 'symbol', 'svg',
    ];
    private const ATTRIBUTES = [
        'd', 'x', 'x1', 'x2', 'y', 'y1', 'y2', 'cx', 'cy', 'fx', 'fy', 'r', 'rx', 'ry', 'fr', 'points',
        'width', 'height', 'viewBox', 'preserveAspectRatio', 'transform', 'pathLength', 'id',
        'fill', 'fill-rule', 'fill-opacity', 'stroke', 'stroke-width', 'stroke-opacity', 'stroke-linecap',
        'stroke-linejoin', 'stroke-miterlimit', 'stroke-dasharray', 'stroke-dashoffset', 'opacity', 'color',
        'clip-path', 'clip-rule', 'clipPathUnits', 'mask', 'maskUnits', 'maskContentUnits',
        'gradientUnits', 'gradientTransform', 'spreadMethod', 'offset', 'stop-color', 'stop-opacity',
        'patternUnits', 'patternContentUnits', 'patternTransform', 'href', 'overflow',
        'marker-start', 'marker-mid', 'marker-end', 'markerHeight', 'markerWidth', 'markerUnits', 'orient', 'refX', 'refY',
    ];
    private const PAINT = ['fill', 'stroke', 'color', 'stop-color'];
    private const REFERENCES = ['clip-path', 'mask', 'marker-start', 'marker-mid', 'marker-end'];
    private const IMPORT_METADATA = [
        'class', 'role', 'version', 'aria-label', 'font-family', 'font-weight', 'font-size', 'letter-spacing',
        'text-anchor', 'word-spacing',
    ];
    private const IMPORT_LAYOUT = [
        'line-height:125%;text-align:center', 'line-height:125%;text-align:start',
        '-inkscape-stroke:none', '-inkscape-font-specification:"Ubuntu Bold"',
    ];
    private const IMPORT_MARKERS = [
        'marker:none', 'line-height:normal;text-indent:0;text-align:start;text-decoration-line:none;text-transform:none;marker:none',
    ];
    private const NUMBER = '[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?';
    private const ID = '[A-Za-z_][A-Za-z0-9_.:-]*';

    /** @var array<string, true> */
    private array $ids = [];

    /** @var array<string, true> */
    private array $references = [];

    private function __construct(private readonly bool $import) {}

    /** @return array{array<string, string>, string} */
    public static function parse(string $source, bool $import = false): array
    {
        if (!\class_exists(\DOMDocument::class)) {
            throw new \RuntimeException('Enable the PHP DOM extension to load custom and brand SVG icons.');
        }
        if (\strlen($source) > 524288 || \str_contains($source, self::ID_PREFIX)) {
            throw new \InvalidArgumentException('Invalid icon SVG size or data.');
        }
        $doc = new \DOMDocument();
        $doc->resolveExternals = false;
        $doc->substituteEntities = false;
        $doc->preserveWhiteSpace = false;
        if ($source === '' || \stripos($source, '<!DOCTYPE') !== false
            || !$doc->loadXML($source, \LIBXML_NONET | \LIBXML_NOERROR | \LIBXML_NOWARNING)
            || $doc->doctype !== null || $doc->documentElement === null
            || $doc->documentElement->namespaceURI !== self::NS || $doc->documentElement->localName !== 'svg') {
            throw new \InvalidArgumentException('An icon must be a standalone SVG document with an SVG namespace.');
        }

        $parser = new self($import);
        $root = $doc->documentElement;
        $attributes = $parser->attributes($root);
        $viewBox = \preg_split('/[\s,]+/', \trim($attributes['viewBox'] ?? '')) ?: [];
        if (\count($viewBox) !== 4) {
            throw new \InvalidArgumentException('An icon SVG needs a four-number viewBox.');
        }
        foreach ($viewBox as $number) {
            if (\preg_match('/\A' . self::NUMBER . '\z/', $number) !== 1 || !\is_finite((float) $number)) {
                throw new \InvalidArgumentException('Invalid SVG viewBox number.');
            }
        }
        if ((float) $viewBox[2] <= 0 || (float) $viewBox[3] <= 0) {
            throw new \InvalidArgumentException('An icon SVG needs a positive viewBox width and height.');
        }
        $attributes['viewBox'] = \implode(' ', $viewBox);
        unset($attributes['width'], $attributes['height']);
        $body = $parser->children($root);
        if ($body === '' || \array_diff_key($parser->references, $parser->ids) !== []) {
            throw new \InvalidArgumentException('An icon must contain artwork and reference only IDs in its own SVG.');
        }

        return [$attributes, $body];
    }

    /** @param array<string, string> $values */
    public static function markup(array $values): string
    {
        $markup = '';
        foreach ($values as $name => $value) {
            $markup .= ' ' . $name . '="' . \htmlspecialchars($value, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8') . '"';
        }

        return $markup;
    }

    public static function hasReferences(string $markup): bool
    {
        return \str_contains($markup, self::ID_PREFIX);
    }

    public static function namespaced(string $markup, string $scope): string
    {
        return \str_replace(self::ID_PREFIX, 'lphp-icon-' . $scope . '-', $markup);
    }

    public static function color(string $value): bool
    {
        return \preg_match('/\A(?:#[0-9a-f]{3,8}|[a-z][a-z-]*)\z/i', $value) === 1;
    }

    private function children(\DOMElement $parent): string
    {
        $markup = '';
        foreach ($parent->childNodes as $child) {
            if ($child instanceof \DOMComment || ($child instanceof \DOMText && \trim($child->data) === '')) {
                continue;
            }
            if (!$child instanceof \DOMElement || $child->namespaceURI !== self::NS) {
                throw new \InvalidArgumentException('Unsupported SVG content.');
            }
            $name = $child->localName;
            if (\in_array($name, ['title', 'desc', 'metadata'], true)) {
                continue;
            }
            if (!\in_array($name, self::ELEMENTS, true)) {
                throw new \InvalidArgumentException('Unsupported SVG element: ' . $name);
            }
            $attributes = $this->attributes($child);
            $nested = $this->children($child);
            $markup .= '<' . $name . self::markup($attributes) . ($nested === '' ? '/>' : '>' . $nested . '</' . $name . '>');
        }

        return $markup;
    }

    /** @return array<string, string> */
    private function attributes(\DOMElement $element): array
    {
        $values = [];
        foreach ($element->attributes as $attribute) {
            $name = $attribute->localName;
            $value = \trim($attribute->value);
            if ($attribute->nodeName === 'xlink:href' && $attribute->namespaceURI === 'http://www.w3.org/1999/xlink') {
                $name = 'href';
            } elseif ($attribute->namespaceURI !== null) {
                if ($this->import && $attribute->nodeName === 'xml:space') {
                    continue;
                }
                throw new \InvalidArgumentException('Unsupported SVG attribute namespace.');
            }

            if ($this->import && \in_array($name, self::IMPORT_METADATA, true)) {
                continue;
            }
            if ($this->import && $name === 'style' && $value === 'width:0') {
                $values['width'] = '0';
                continue;
            }
            if ($this->import && $name === 'style' && \in_array($value, self::IMPORT_MARKERS, true)) {
                $values['marker-start'] = $values['marker-mid'] = $values['marker-end'] = 'none';
                continue;
            }
            if ($this->import && $name === 'style' && \in_array($value, self::IMPORT_LAYOUT, true)) {
                continue;
            }
            if (!\in_array($name, self::ATTRIBUTES, true)) {
                throw new \InvalidArgumentException('Unsupported SVG attribute: ' . $name);
            }
            $values[$name] = $this->value($name, $value);
        }

        return $values;
    }

    private function value(string $name, string $value): string
    {
        if ($name === 'id' && \preg_match('/\A' . self::ID . '\z/', $value) === 1 && !isset($this->ids[$value])) {
            $this->ids[$value] = true;

            return self::ID_PREFIX . $value;
        }
        if ($name === 'href' && \preg_match('/\A#(' . self::ID . ')\z/', $value, $match) === 1) {
            $this->references[$match[1]] = true;

            return '#' . self::ID_PREFIX . $match[1];
        }
        $paint = \in_array($name, self::PAINT, true);
        $reference = \in_array($name, self::REFERENCES, true);
        if (($paint || $reference) && \preg_match('/\Aurl\(#(' . self::ID . ')\)\z/', $value, $match) === 1) {
            $this->references[$match[1]] = true;

            return 'url(#' . self::ID_PREFIX . $match[1] . ')';
        }
        if (($paint && self::color($value)) || ($reference && $value === 'none')) {
            return $value;
        }
        if (!$paint && !$reference && !\in_array($name, ['href', 'id'], true)
            && \preg_match('/\A[A-Za-z0-9.,%+()\s-]*\z/', $value) === 1) {
            return $value;
        }

        throw new \InvalidArgumentException('Invalid or external SVG attribute value: ' . $name);
    }
}
