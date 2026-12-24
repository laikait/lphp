<?php

declare(strict_types=1);

namespace App\Tests\Unit\Asset;

use App\Engine\Asset\AssetBundle;
use App\Engine\Asset\AssetKind;
use App\Engine\Asset\AssetManager;
use App\Engine\Asset\AssetRegistry;
use App\Engine\Asset\AssetResolver;
use App\Engine\Asset\AssetServer;
use App\Engine\Asset\BundleStore;
use App\Engine\Filter\FilterEngine;
use App\Engine\Http\Request;
use App\Engine\Http\Response;
use App\Tests\Support\TestCase;

final class AssetBundleTest extends TestCase
{
    private string $root;

    private AssetRegistry $registry;

    protected function setUp(): void
    {
        $this->root = \sys_get_temp_dir() . '/framework-bundle-' . \bin2hex(\random_bytes(6));
        \mkdir($this->root . '/core/css', 0o777, true);
        \mkdir($this->root . '/core/js', 0o777, true);
        \file_put_contents($this->root . '/core/css/a.css', 'a{}');
        \file_put_contents($this->root . '/core/css/b.css', 'b{}');
        \file_put_contents($this->root . '/core/js/x.js', 'var x=1');
        \file_put_contents($this->root . '/core/js/y.js', 'var y=2');
        \file_put_contents($this->root . '/core/secret.php', '<?php');

        $this->registry = new AssetRegistry();
        $this->registry->publish(AssetKind::Core, null, $this->root . '/core');
    }

    protected function tearDown(): void
    {
        foreach (['core/css', 'core/js', 'core'] as $directory) {
            \array_map('unlink', \glob($this->root . '/' . $directory . '/*.*') ?: []);
            @\rmdir($this->root . '/' . $directory);
        }

        @\rmdir($this->root);

        parent::tearDown();
    }

    private function bundle(): AssetBundle
    {
        return new AssetBundle(new AssetManager($this->registry, new AssetResolver()));
    }

    private function serve(string $url): Response
    {
        $path = (string) \parse_url($url, \PHP_URL_PATH);
        $server = new AssetServer($this->registry, new AssetResolver(), new FilterEngine());

        return $server->serve(Request::create('GET', $url), $path);
    }

    public function test_many_stylesheets_become_one_link_in_order_without_duplicates(): void
    {
        $bundle = $this->bundle();
        $bundle->style('css/a.css', 'core');
        $bundle->style('css/b.css', 'core');
        $bundle->style('css/a.css', 'core');

        $tag = $bundle->styleTag();

        self::assertSame(1, \substr_count($tag, '<link'));
        self::assertStringContainsString('f=core:css/a.css,core:css/b.css', $tag);
        self::assertSame('', $this->bundle()->styleTag());
    }

    public function test_classic_scripts_are_bundled_and_modules_stay_separate(): void
    {
        $bundle = $this->bundle();
        $bundle->script('js/x.js', 'core');
        $bundle->script('js/y.js', 'core');
        $bundle->script('js/x.js', 'core', null, true);

        $tags = $bundle->scriptTags();

        self::assertSame(1, \substr_count($tags, '<script type="module"'));
        self::assertSame(2, \substr_count($tags, '<script'));
        self::assertStringContainsString('bundle.js?f=core:js/x.js,core:js/y.js', $tags);
    }

    public function test_the_bundle_url_serves_the_members_joined(): void
    {
        $bundle = $this->bundle();
        $bundle->style('css/a.css', 'core');
        $bundle->style('css/b.css', 'core');
        $url = \html_entity_decode(\explode('"', $bundle->styleTag())[3]);

        $response = $this->serve($url);

        self::assertSame(200, $response->status());
        self::assertSame("a{}\nb{}", $response->body());
        self::assertStringContainsString('immutable', $response->header('Cache-Control') ?? '');
        self::assertStringContainsString('text/css', $response->header('Content-Type') ?? '');
    }

    public function test_javascript_members_are_separated_so_a_missing_semicolon_cannot_merge_them(): void
    {
        self::assertSame("var x=1;\nvar y=2", $this->serve('/assets/bundle.js?f=core:js/x.js,core:js/y.js')->body());
    }

    public function test_the_etag_is_stable_for_the_same_bytes(): void
    {
        $first = $this->serve('/assets/bundle.css?f=core:css/a.css');
        $again = $this->serve('/assets/bundle.css?f=core:css/a.css');

        self::assertSame($first->header('ETag'), $again->header('ETag'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refused')]
    public function test_anything_unacceptable_is_a_404(string $url): void
    {
        self::assertSame(404, $this->serve($url)->status());
    }

    /** @return iterable<string, array{string}> */
    public static function refused(): iterable
    {
        yield 'traversal' => ['/assets/bundle.css?f=core:../secret.css'];
        yield 'not served' => ['/assets/bundle.css?f=core:secret.php'];
        yield 'wrong type' => ['/assets/bundle.css?f=core:js/x.js'];
        yield 'missing file' => ['/assets/bundle.css?f=core:css/nope.css'];
        yield 'unknown kind' => ['/assets/bundle.css?f=bogus:css/a.css'];
        yield 'no list' => ['/assets/bundle.css'];
        yield 'empty entry' => ['/assets/bundle.css?f=core:css/a.css,'];
    }

    public function test_the_joined_body_is_stored_as_a_file_and_follows_a_changed_file(): void
    {
        $directory = $this->root . '/store';
        $url = '/assets/bundle.css?f=core:css/a.css,core:css/b.css';
        // A new server per request, as in production: a resolver remembers a file's stat.
        $get = fn(bool $debug = false): Response => (new AssetServer($this->registry, new AssetResolver(), new FilterEngine(), $debug, null, new BundleStore($directory)))
            ->serve(Request::create('GET', $url), '/assets/bundle.css');

        self::assertSame("a{}\nb{}", $get()->body());
        self::assertCount(1, \glob($directory . '/*.css') ?: []);
        self::assertSame([], \glob($directory . '/*.tmp') ?: []);

        // Same size and mtime: the stored body is served without reading the file.
        $time = (int) \filemtime($this->root . '/core/css/a.css');
        \file_put_contents($this->root . '/core/css/a.css', 'x{}');
        \touch($this->root . '/core/css/a.css', $time);
        self::assertSame("a{}\nb{}", $get()->body());

        // Debug never reads or writes the store.
        self::assertSame("x{}\nb{}", $get(true)->body());
        self::assertCount(1, \glob($directory . '/*.css') ?: []);

        // A changed size is a new key, hence a new file.
        \file_put_contents($this->root . '/core/css/a.css', 'xx{}');
        self::assertSame("xx{}\nb{}", $get()->body());
        self::assertCount(2, \glob($directory . '/*.css') ?: []);

        \array_map('unlink', \glob($directory . '/*') ?: []);
        @\rmdir($directory);
    }

    public function test_an_unwritable_store_still_serves_the_bundle(): void
    {
        $blocked = $this->root . '/core/css/a.css/store'; // a file's "child": mkdir must fail
        $server = new AssetServer($this->registry, new AssetResolver(), new FilterEngine(), false, null, new BundleStore($blocked));

        $response = $server->serve(Request::create('GET', '/assets/bundle.css?f=core:css/b.css'), '/assets/bundle.css');

        self::assertSame(200, $response->status());
        self::assertSame('b{}', $response->body());
    }

    public function test_an_unchanged_bundle_is_a_304_without_a_body(): void
    {
        $server = new AssetServer($this->registry, new AssetResolver(), new FilterEngine());
        $url = '/assets/bundle.css?f=core:css/a.css';
        $etag = (string) $server->serve(Request::create('GET', $url), '/assets/bundle.css')->header('ETag');

        $again = $server->serve(Request::create('GET', $url, ['headers' => ['If-None-Match' => $etag]]), '/assets/bundle.css');

        self::assertSame(304, $again->status());
    }

    public function test_lists_name_what_a_page_registered_and_warm_stores_it(): void
    {
        $bundle = $this->bundle();
        $bundle->style('css/a.css', 'core');
        $bundle->style('css/b.css', 'core');
        $bundle->script('js/x.js', 'core');

        self::assertSame(['css' => 'core:css/a.css,core:css/b.css', 'js' => 'core:js/x.js'], $bundle->lists());

        $directory = $this->root . '/warm';
        $server = new AssetServer($this->registry, new AssetResolver(), new FilterEngine(), false, null, new BundleStore($directory));

        self::assertTrue($server->warm('css', $bundle->lists()['css']));
        self::assertFalse($server->warm('css', 'core:css/missing.css'));
        self::assertCount(1, \glob($directory . '/*.css') ?: []);
        self::assertSame("a{}\nb{}", \file_get_contents((\glob($directory . '/*.css') ?: [''])[0]));

        \array_map('unlink', \glob($directory . '/*') ?: []);
        @\rmdir($directory);
    }
}
