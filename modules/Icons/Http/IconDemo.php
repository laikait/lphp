<?php

declare(strict_types=1);

namespace App\Modules\Icons\Http;

use App\Engine\Http\Request;
use App\Engine\Http\Response;
use App\Engine\Template\TemplateManager;
use App\Modules\Icons\IconFactory;

final class IconDemo
{
    private const PAGE_SIZE = 36;
    private const PACKS = ['ui' => 'Interface', 'brand' => 'Brands', 'flag' => 'Flags'];
    private const VARIANTS = [
        'outline' => 'Outline', 'filled' => 'Filled', 'logo' => 'Logo',
        '4x3' => 'Rectangular', '4x2' => 'Wide (4×2)', '1x1' => 'Square',
    ];
    private const WEIGHTS = ['normal' => 'Normal', 'thin' => 'Thin', 'bold' => 'Bold'];

    public function __invoke(Request $request, TemplateManager $templates, IconFactory $icons): Response
    {
        $catalog = $icons->catalog();
        $packs = self::PACKS;
        foreach (\array_keys($catalog) as $pack) {
            $packs[$pack] ??= \ucwords(\str_replace(['-', '_'], ' ', $pack));
        }
        $query = \trim(\mb_substr(self::query($request, 'q'), 0, 100, 'UTF-8'));
        $selectedPack = self::query($request, 'pack');
        $selectedVariant = self::query($request, 'variant');
        $selectedWeight = self::query($request, 'weight');
        $selectedPack = isset($packs[$selectedPack]) ? $selectedPack : '';
        $selectedVariant = isset(self::VARIANTS[$selectedVariant]) ? $selectedVariant : '';
        $selectedWeight = isset(self::WEIGHTS[$selectedWeight]) ? $selectedWeight : 'normal';
        $words = \preg_split('/\s+/u', \mb_strtolower($query, 'UTF-8'), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        $matches = [];
        foreach ($catalog as $pack => $entries) {
            if ($selectedPack !== '' && $pack !== $selectedPack) {
                continue;
            }
            foreach ($entries as $entry) {
                $text = \mb_strtolower($entry['name'] . ' ' . $entry['title'] . ' ' . $entry['category'] . ' ' . \implode(' ', $entry['keywords']), 'UTF-8');
                foreach ($words as $word) {
                    if (!\str_contains($text, $word)) {
                        continue 2;
                    }
                }
                foreach ($entry['variants'] as $variant) {
                    if ($selectedVariant === '' || $variant === $selectedVariant) {
                        $matches[] = [$entry, $variant];
                    }
                }
            }
        }

        $count = \count($matches);
        $pages = \max(1, (int) \ceil($count / self::PAGE_SIZE));
        $page = \max(1, \min($pages, (int) self::query($request, 'page')));
        $offset = ($page - 1) * self::PAGE_SIZE;
        $result = [];
        foreach (\array_slice($matches, $offset, self::PAGE_SIZE) as [$entry, $variant]) {
            $name = $entry['name'];
            $preview = ['size' => 36, 'variant' => $variant];
            $twigOptions = $phpOptions = '';
            if ($variant === 'outline' && $selectedWeight !== 'normal') {
                $preview['weight'] = $selectedWeight;
                $twigOptions = ", weight: '$selectedWeight'";
                $phpOptions = ", 'weight' => '$selectedWeight'";
            }
            $result[] = [
                'name' => $name,
                'title' => $entry['title'],
                'category' => $entry['category'],
                'preview' => $preview,
                'style' => self::VARIANTS[$variant],
                'twig' => \sprintf("{{ icon('%s', { variant: '%s', size: 24%s }) }}", $name, $variant, $twigOptions),
                'php' => \sprintf("<?= \$view->call('icon', '%s', ['variant' => '%s', 'size' => 24%s]) ?>", $name, $variant, $phpOptions),
                'guidelines' => self::link($entry['guidelines'] ?? null),
                'source' => self::link($entry['source'] ?? null),
                'license' => $entry['license']['type'] ?? null,
                'licenseUrl' => self::link($entry['license']['url'] ?? null),
            ];
        }

        $path = $request->basePath() . '/icons-demo';
        $filters = ['q' => $query, 'pack' => $selectedPack, 'variant' => $selectedVariant, 'weight' => $selectedWeight];
        $url = static fn(int $number): string => $path . '?' . \http_build_query([...$filters, 'page' => $number], encoding_type: \PHP_QUERY_RFC3986);

        return (new Response($templates->render('@Icons/icons-demo', [
            'home' => $request->basePath() . '/', 'path' => $path, 'packs' => $packs, 'variants' => self::VARIANTS,
            'filters' => $filters, 'weights' => self::WEIGHTS, 'results' => $result, 'count' => $count,
            'brandAvailable' => $catalog['brand'] !== [], 'hasBrandExample' => $icons->has('brand:firefox'),
            'page' => $page, 'pages' => $pages, 'first' => $offset + 1, 'last' => \min($offset + self::PAGE_SIZE, $count),
            'previous' => $page > 1 ? $url($page - 1) : null,
            'next' => $page < $pages ? $url($page + 1) : null,
        ]), 200, ['Cache-Control' => 'no-store']))->withContentType('text/html');
    }

    private static function query(Request $request, string $name): string
    {
        $value = $request->query($name);

        return \is_string($value) ? \mb_scrub($value, 'UTF-8') : '';
    }

    private static function link(?string $url): ?string
    {
        return $url !== null && \preg_match('~\Ahttps?://~i', $url) === 1 && \filter_var($url, \FILTER_VALIDATE_URL) !== false ? $url : null;
    }
}
