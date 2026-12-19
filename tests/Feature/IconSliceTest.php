<?php

declare(strict_types=1);

namespace App\Tests\Feature;

use App\Engine\Filter\FilterEngine;
use App\Engine\Http\Request;
use App\Engine\Icons\IconFactory;
use App\Engine\Template\TemplateHelpers;
use App\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class IconSliceTest extends TestCase
{
    public function test_the_template_helper_renders_the_expected_styles_and_accessibility_attributes(): void
    {
        $app = $this->shippedApplication(['Icons' => ['enabled' => true]])->boot();
        $icons = $app->container()->get(IconFactory::class);
        $helpers = $app->container()->get(TemplateHelpers::class);
        self::assertArrayHasKey('icon', $helpers->functions());
        self::assertSame('Icons', $helpers->functions()['icon']->module);
        $legacy = 'App\\Modules\\Icons\\IconFactory';
        self::assertTrue(\class_exists($legacy, false));
        self::assertSame($icons, $app->container()->get($legacy));
        $app->container()->get(FilterEngine::class)->add(
            'icon.options',
            static fn(array $options, string $name): array => $name === 'search' ? $options + ['size' => 20] : $options,
        );

        $outline = $helpers->callFunction('icon', 'ui:search');
        self::assertIsString($outline);
        self::assertStringContainsString('<svg ', $outline);
        self::assertStringContainsString('stroke="currentColor"', $outline);
        self::assertStringContainsString('width="20" height="20"', $outline);
        self::assertStringContainsString('aria-hidden="true"', $outline);
        self::assertStringContainsString('width="32"', $icons->render('search', ['size' => 32]));

        $filled = $icons->render('heart', ['variant' => 'filled', 'label' => 'Favorite "article"']);
        self::assertStringContainsString('fill="currentColor"', $filled);
        self::assertStringContainsString('role="img" aria-label="Favorite &quot;article&quot;"', $filled);
        self::assertStringNotContainsString('aria-hidden', $filled);
        self::assertStringContainsString('width="24" height="18"', $icons->render('flag:bd'));
        self::assertStringContainsString('width="24" height="24"', $icons->render('flag:bd', ['variant' => '1x1']));
        self::assertTrue($icons->has('flag:bd', '4x2'));
        $wide = $icons->render('flag:bd', ['variant' => '4x2', 'size' => 32]);
        self::assertStringContainsString('width="32" height="16"', $wide);
        self::assertStringContainsString('preserveAspectRatio="xMidYMid meet"', $wide);
        self::assertStringContainsString('width="31" height="15.5"', $icons->render('flag:bd', ['variant' => '4x2', 'size' => 31]));
        self::assertFalse($icons->has('flag:bd', 'outline'));
        self::assertFalse($icons->has('../search'));
    }

    public function test_custom_svg_ids_and_references_are_unique_on_each_render(): void
    {
        $icons = new IconFactory(new FilterEngine());
        $icons->register('billing:invoice-paid', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24">'
            . '<defs><clipPath id="cut"><rect width="8" height="8"/></clipPath></defs>'
            . '<path clip-path="url(#cut)" d="M1 1h8v8H1z"/></svg>');
        $first = $icons->render('billing:invoice-paid');
        $second = $icons->render('billing:invoice-paid');
        self::assertNotSame($first, $second);
        foreach ([$first, $second] as $svg) {
            $doc = new \DOMDocument();
            self::assertTrue($doc->loadXML($svg));
            $id = $doc->getElementsByTagName('clipPath')->item(0)?->getAttribute('id');
            self::assertIsString($id);
            self::assertStringStartsWith('lphp-icon-', $id);
            self::assertStringContainsString('clip-path="url(#' . $id . ')"', $svg);
        }
        self::assertSame('billing:invoice-paid', $icons->catalog()['billing'][0]['name'] ?? null);
    }

    public function test_outline_weights_preserve_the_default_and_allow_an_exact_override(): void
    {
        $icons = new IconFactory(new FilterEngine());
        self::assertSame($icons->render('search'), $icons->render('search', ['weight' => 'normal']));
        self::assertStringContainsString('stroke-width="1"', $icons->render('search', ['weight' => 'thin']));
        self::assertStringContainsString('stroke-width="3"', $icons->render('search', ['weight' => 'bold']));
        self::assertStringContainsString('stroke-width="1.5"', $icons->render('search', ['weight' => 'bold', 'stroke_width' => 1.5]));
        self::assertSame($icons->render('heart', ['variant' => 'filled']), $icons->render('heart', ['variant' => 'filled', 'weight' => 'bold']));

        $this->expectException(\InvalidArgumentException::class);
        $icons->render('search', ['weight' => 'heavy']);
    }

    public function test_aliases_follow_their_target_and_reject_cycles(): void
    {
        $icons = new IconFactory(new FilterEngine());
        $icons->alias('action:save', 'orders:save');
        self::assertFalse($icons->has('action:save'));
        $icons->alias('orders:save', 'ui:device-floppy');
        self::assertTrue($icons->has('action:save'));
        self::assertSame($icons->render('device-floppy'), $icons->render('action:save'));
        self::assertSame('action:save', $icons->catalog()['action'][0]['name'] ?? null);

        $icons->alias('action:next', 'orders:next');
        $this->expectException(\InvalidArgumentException::class);
        $icons->alias('orders:next', 'action:next');
    }

    public function test_badges_and_rtl_can_be_opted_into(): void
    {
        $icons = new IconFactory(new FilterEngine());
        $svg = $icons->render('arrow-right', [
            'flip' => 'rtl', 'badge' => 'warning', 'badge_position' => 'top-left', 'label' => 'Next with warning',
        ]);
        self::assertStringContainsString('aria-label="Next with warning"', $svg);
        self::assertStringContainsString('<g class="lphp-icon-mirror">', $svg);
        self::assertStringContainsString('</g><svg class="lphp-icon-badge" aria-hidden="true"', $svg);
        self::assertStringContainsString('x="0" y="0" width="12" height="12"', $svg);
    }

    public function test_the_optional_brand_pack_can_render_logos_and_catalog_colors(): void
    {
        $icons = new IconFactory(new FilterEngine());
        if (!$icons->has('brand:firefox')) {
            self::markTestSkipped('The Icons module’s optional logo pack is not installed.');
        }
        self::assertStringContainsString('fill="currentColor"', $icons->render('brand:github'));
        self::assertStringNotContainsString('color="#ff7139"', $icons->render('brand:firefox'));
        $icons->alias('social:browser', 'brand:firefox');
        self::assertStringContainsString('color="#ff7139"', $icons->render('social:browser', ['color' => 'brand']));
    }

    public function test_sprites_deduplicate_aliases_and_keep_definitions_scoped(): void
    {
        $icons = new IconFactory(new FilterEngine());
        $icons->register('orders:mark', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="-4 -2 24 24">'
            . '<defs><clipPath id="cut"><rect width="8" height="8"/></clipPath></defs>'
            . '<path clip-path="url(#cut)" d="M1 1h8v8H1z"/></svg>');
        $icons->alias('orders:alias', 'orders:mark');
        $set = $icons->sprite('orders', ['orders:mark', 'orders:alias', ['name' => 'heart', 'variant' => 'filled']]);
        self::assertSame(2, \substr_count($set, '<symbol '));
        $doc = new \DOMDocument();
        self::assertTrue($doc->loadXML($set));
        $symbol = $doc->getElementsByTagName('symbol')->item(0)?->getAttribute('id');
        self::assertIsString($symbol);
        $clip = $doc->getElementsByTagName('clipPath')->item(0)?->getAttribute('id');
        self::assertIsString($clip);
        self::assertStringContainsString('clip-path="url(#' . $clip . ')"', $set);
        $ref = $icons->render('orders:alias', ['sprite' => 'orders', 'size' => 18, 'weight' => 'thin']);
        self::assertStringContainsString('<use href="#' . $symbol . '" x="-4" y="-2" width="24" height="24"/>', $ref);
        self::assertStringContainsString('width="18" height="18"', $ref);
        self::assertStringContainsString('stroke-width="1"', $ref);
        self::assertStringNotContainsString('<path', $ref);
        self::assertStringNotContainsString($symbol, $icons->sprite('another-set', ['orders:alias']));
    }

    #[DataProvider('unsupportedArtwork')]
    public function test_custom_svg_rejects_unsupported_content(string $artwork): void
    {
        $icons = new IconFactory(new FilterEngine());
        $this->expectException(\InvalidArgumentException::class);
        $icons->register('billing:unsafe', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24">' . $artwork . '</svg>');
    }

    /** @return iterable<string, array{string}> */
    public static function unsupportedArtwork(): iterable
    {
        yield 'script' => ['<script>void 0</script>'];
        yield 'event attribute' => ['<path onload="void 0" d="M0 0"/>'];
        yield 'external reference' => ['<use href="https://example.invalid/icons.svg#cloud"/>'];
        yield 'unknown local target' => ['<use href="#outside"/>'];
        yield 'external paint' => ['<path fill="url(https://example.invalid/paint.svg)" d="M0 0"/>'];
        yield 'html subtree' => ['<foreignObject><div xmlns="http://www.w3.org/1999/xhtml"/></foreignObject>'];
    }

    public function test_the_catalog_demo_filters_artwork_and_serves_assets_below_a_base_path(): void
    {
        $app = $this->shippedApplication(['Icons' => ['enabled' => true, 'demo' => true], 'app' => ['env' => 'local'], 'http' => ['base_path' => '/site']]);
        $request = ['basePath' => '/site'];
        $result = $app->handle(Request::create('GET', '/site/icons-demo?q=Bangladesh&pack=flag&variant=1x1', $request));
        self::assertSame(200, $result->status());
        self::assertStringContainsString('Showing 1–1 of 1 icons', $result->body());
        self::assertStringContainsString('action="/site/icons-demo"', $result->body());
        self::assertStringContainsString('<h2>Bangladesh</h2>', $result->body());
        self::assertStringContainsString('flag:bd', $result->body());
        self::assertStringContainsString('width="36" height="36"', $result->body());
        self::assertStringContainsString('id="icon-examples"', $result->body());
        self::assertStringContainsString('lphp-icon-badge', $result->body());
        self::assertStringContainsString('/site/assets/module/Icons/icons.css?v=', $result->body());
        if (\preg_match('~href="(/site/assets/module/Icons/icons-demo\.css\?v=[a-f0-9]+)"~', $result->body(), $match) !== 1) {
            self::fail('The demo did not use a versioned module stylesheet.');
        }
        self::assertSame(200, $app->handle(Request::create('GET', $match[1], $request))->status());

        $page = $app->handle(Request::create('GET', '/site/icons-demo?pack=ui&variant=outline&page=2', $request));
        self::assertStringContainsString('Showing 37–72 of 5,509 icons', $page->body());
        self::assertSame(36, \substr_count($page->body(), '<article class="tile">'));

        $wide = $app->handle(Request::create('GET', '/site/icons-demo?pack=flag&variant=4x2', $request));
        self::assertSame(200, $wide->status());
        self::assertStringContainsString('Showing 1–36 of 271 icons', $wide->body());
        self::assertStringContainsString('width="36" height="18"', $wide->body());

        $bold = $app->handle(Request::create('GET', '/site/icons-demo?pack=ui&variant=outline&weight=bold', $request));
        self::assertSame(200, $bold->status());
        self::assertStringContainsString('stroke-width="3"', $bold->body());
        self::assertStringContainsString("weight: 'bold'", \html_entity_decode($bold->body(), \ENT_QUOTES, 'UTF-8'));
        self::assertStringContainsString('weight=bold', $bold->body());
    }

    public function test_the_demo_needs_explicit_activation(): void
    {
        $app = $this->shippedApplication(['Icons' => ['enabled' => true], 'app' => ['env' => 'production']]);
        $gallery = $app->handle(Request::create('GET', '/icons-demo'));
        self::assertSame(404, $gallery->status());
    }

    public function test_the_application_works_with_icons_disabled_or_absent(): void
    {
        foreach ([['disabled' => ['Icons']], ['paths' => ['modules/Shared']]] as $modules) {
            $app = $this->shippedApplication(['app' => ['env' => 'local'], 'modules' => $modules])->boot();
            $helpers = $app->container()->get(TemplateHelpers::class);
            foreach (['icon', 'icon_styles', 'icon_sprite'] as $helper) {
                self::assertFalse($helpers->hasFunction($helper));
            }
            self::assertSame(200, $app->handle(Request::create('GET', '/'))->status());
            self::assertSame(404, $app->handle(Request::create('GET', '/icons-demo'))->status());
            self::assertSame(404, $app->handle(Request::create('GET', '/assets/module/Icons/icons.css'))->status());
        }
    }
}
