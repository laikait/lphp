<?php

declare(strict_types=1);

namespace App\Tests\Feature;

use App\Engine\Config\Config;
use App\Engine\Database\ConnectionManager;
use App\Engine\Http\HttpException;
use App\Engine\Http\Request;
use App\Engine\Http\UploadedFile;
use App\Engine\Icons\IconFactory;
use App\Engine\Media\MediaManager;
use App\Engine\Model\Model;
use App\Engine\Presentation\DataTable;
use App\Engine\Presentation\FormBuilder;
use App\Engine\Presentation\RichText;
use App\Engine\Presentation\Table;
use App\Engine\Routing\RouteCollector;
use App\Engine\Routing\Router;
use App\Engine\Routing\RoutingException;
use App\Engine\Schema\Field;
use App\Engine\Schema\SchemaException;
use App\Engine\Storage\Storage;
use App\Tests\Support\TestCase;

final class PresentationTest extends TestCase
{
    public function test_named_targets_follow_route_changes_and_bind_only_declared_row_parameters(): void
    {
        foreach (['catalog', 'stock'] as $prefix) {
            $container = $this->shippedApplication()->boot()->container();
            $router = $container->get(Router::class);
            $routes = new RouteCollector($router);
            $handler = static fn(): string => '';
            $routes->get("/$prefix", $handler)->name('products.index');
            $routes->get("/$prefix/{id}/change", $handler)->where('id', '[0-9]+')->name('products.edit');
            $routes->patch("/$prefix/{product}", $handler)->name('products.update');
            $routes->delete("/$prefix/{id}", $handler)->name('products.delete');
            $routes->post("/$prefix/archive", $handler)->name('products.archive');
            $routes->get("/$prefix/{shop}/{slug}", $handler)->name('products.view');
            $request = Request::create('GET', '/demo/other', ['basePath' => '/demo']);
            $form = $container->get(FormBuilder::class)->create('item', $request)
                ->action('products.update', ['product' => 7])->text('name')
                ->select('choice')->remote('products.index', static fn(): bool => true);
            $html = $form->render();
            self::assertStringContainsString('action="/demo/' . $prefix . '/7"', $html);
            self::assertStringContainsString('name="_method" value="PATCH"', $html);
            self::assertStringContainsString('data-remote="/demo/' . $prefix . '"', $html);
            $db = ConnectionManager::fromArray(['test' => ['dsn' => 'sqlite::memory:']])->connection();
            $db->execute('CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT)');
            $db->execute("INSERT INTO products VALUES (7, 'Tea & Coffee')");
            $table = $container->get(DataTable::class)->query($db->table('products'), $request)
                ->endpoint('products.index')->column('id')->sortable()->column('name')
                ->editable('products.update', parameters: ['product' => '{id}'])
                ->action('Edit', 'products.edit')->action('Delete', 'products.delete')
                ->action('View', 'products.view', parameters: ['shop' => 'store 1', 'slug' => '{name}'])
                ->bulkAction('Archive', 'products.archive');
            $html = $table->render();
            self::assertSame(3, \substr_count($html, 'name="_token"'));
            foreach (['href="/demo/' . $prefix . '/7/change"', 'formaction="/demo/' . $prefix . '/archive"',
                'href="/demo/' . $prefix . '/store%201/Tea%20%26%20Coffee"', 'name="_method" value="DELETE"',
                'name="_method" value="PATCH"', 'href="/demo/' . $prefix . '?sort=id'] as $part) {
                self::assertStringContainsString($part, $html);
            }
            self::assertSame('', $router->basePath());
        }
    }

    public function test_row_route_constraints_are_checked_after_permission_filtering(): void
    {
        $container = $this->shippedApplication()->boot()->container();
        $routes = new RouteCollector($container->get(Router::class));
        $routes->get('/items/{id}', static fn(): string => '')->where('id', '[0-9]+')->name('items.show');
        $db = ConnectionManager::fromArray(['test' => ['dsn' => 'sqlite::memory:']])->connection();
        $db->execute('CREATE TABLE items (id TEXT)');
        $db->execute("INSERT INTO items VALUES ('invalid')");
        $table = $container->get(DataTable::class)->query($db->table('items'), Request::create('GET', '/items'))
            ->column('id')->action('Hidden', 'items.show', allows: static fn(): bool => false);
        self::assertStringNotContainsString('>Hidden</a>', $table->render());
        $this->expectException(RoutingException::class);
        $table->action('Show', 'items.show')->render();
    }

    public function test_form_renders_templates_controls_and_translated_labels(): void
    {
        $c = $this->shippedApplication(['Icons' => ['enabled' => true]])->boot()->container();
        $form = $c->get(FormBuilder::class)->create('product', Request::create('GET', '/products'))
            ->action('/save')->grid(2)->ajax()->theme('bootstrap')->classes(['button' => 'save'])
            ->icons($c->get(IconFactory::class))->translate(static fn(string $s): string => $s === 'Name' ? 'Product & title' : $s)
            ->text('name')->required()->fieldIcon('ui:search')->fieldTemplate('components/field')->css('wide')
            ->number('price')->min(0)->max(500)
            ->select('category')->options([1 => 'Tea & coffee', 2 => 'Food'])
            ->radio('status')->options(['live' => 'Live', 'draft' => 'Draft'])
            ->textarea('description')->rows(5)->span(2)
            ->date('available')->checkbox('featured')->checked()
            ->file('image')->accept('image/*')->submit('Save')
            ->fill(['name' => '<title>', 'description' => '</textarea>', 'category' => 1, 'status' => 'live'])
            ->template('components/form');
        $html = $form->render();
        foreach (['data-laika-ajax', 'laika-grid-2', 'laika-span-2', 'form-control wide', 'form-body', 'form-control-group', 'Product &amp; title', 'name="_token"', 'value="&lt;title&gt;"', '&lt;/textarea&gt;', '<svg', 'value="1" selected', 'Tea &amp; coffee', 'value="live" checked', 'rows="5"', 'type="date"', 'type="file"', 'multipart/form-data', 'accept="image/*"', 'laika-button save'] as $part) {
            self::assertStringContainsString($part, $html);
        }
        self::assertFalse($form->schema()->has('image'));
        $get = $c->get(FormBuilder::class)->create('search', Request::create('GET', '/'))->method('GET')->theme('tailwind')->text('q')->render();
        self::assertStringNotContainsString('name="_token"', $get);
        self::assertStringContainsString('rounded border', $get);
    }

    public function test_date_and_time_pickers_keep_native_fields_and_local_values(): void
    {
        $forms = $this->shippedApplication()->boot()->container()->get(FormBuilder::class);
        $values = ['day' => '2024-02-29', 'times' => ['00:05', '12:05'], 'reminder' => '2024-02-29T21:11'];
        $form = $forms->create('event', Request::create('POST', '/', ['body' => $values]))
            ->date('day')->required()->time('times')->repeatable(3)->dateTime('reminder')->bind();
        self::assertSame($values, $form->validated());
        $html = $form->render();
        self::assertSame(4, \substr_count($html, ' data-temporal'));
        foreach (['type="date" name="day"', 'type="time" name="times[]"', 'type="datetime-local" name="reminder"', 'value="2024-02-29T21:11"', 'for="laika-event-day-0"', 'id="laika-event-times-1"'] as $fragment) {
            self::assertStringContainsString($fragment, $html);
        }
        $invalid = $forms->create('event', Request::create('POST', '/', [
            'body' => ['day' => '2025-02-29', 'time' => '24:00', 'reminder' => '2024-02-29T21:11Z'],
        ]))->date('day')->time('time')->dateTime('reminder')->bind();
        self::assertCount(3, $invalid->validate());
    }

    public function test_html_editor_preserves_article_formatting_and_filters_the_submitted_markup(): void
    {
        $forms = $this->shippedApplication()->boot()->container()->get(FormBuilder::class);
        $html = '<h2>চা &amp; coffee</h2><p style="text-align: center"><strong>Hello</strong> <a href="/posts/1">article</a></p>'
            . '<table><tbody><tr><td colspan="2"><p>Tea</p></td></tr></tbody></table><img src="/tea.png" alt="Tea">';
        $html .= '<figure><img src="/uploads/images/tea.png" alt="Tea" title="Tea &amp; coffee"><figcaption>Sylhet</figcaption></figure>';
        $html .= '<figure style="text-align: right"><img src="/tea.png" alt="" style="width: 50%"></figure>';
        $html .= '<figure style="float: left; width: 50%; margin: 0 1rem 1rem 0"><img src="/tea.png" alt="" style="width: 100%"></figure><p>Next to the image</p>';
        self::assertSame(
            '<figure style="float: right; width: 25%; margin: 0 0 1rem 1rem"><img src="/tea.png" alt=""></figure>',
            RichText::clean('<figure style="float:right; width:25%; margin:999px"><img src="/tea.png"></figure>'),
        );
        self::assertSame('<img src="/tea.png" alt="">', RichText::clean('<img src="/tea.png" style="width: 250%">'));
        self::assertSame($html, RichText::clean($html));
        $request = Request::create('POST', '/', ['body' => [
            'story' => $html . '<script>skip</script><p class="other">Final</p>',
            'notes' => '**Notes**',
        ]]);
        $form = $forms->create('article', $request)
            ->richText('story', format: 'html')->required()->richText('notes');
        self::assertSame(['story' => $html . '<p>Final</p>', 'notes' => '**Notes**'], $form->validated());
        $page = $form->render();
        self::assertStringContainsString('data-rich="html"', $page);
        self::assertStringContainsString('data-rich="markdown"', $page);
        self::assertStringContainsString('&lt;h2&gt;', $page);
        self::assertStringNotContainsString('<h2>', $page);
        self::assertStringNotContainsString('skip', $page);
    }

    public function test_editor_toolbar_and_locale_are_scoped_to_each_html_field(): void
    {
        $forms = $this->shippedApplication()->boot()->container()->get(FormBuilder::class);
        $form = $forms->create('edit', Request::create('GET', '/'))
            ->translate(static fn(string $key): string => $key === 'Italic' ? 'Slant' : $key)
            ->richText('story', 'html')->toolbar(['image', '|', 'bold', 'italic'])
            ->editorLocale('BN_bd', ['Bold' => '<heavy>'])
            ->richText('other', 'html')->toolbar('basic');
        $html = $form->render();
        self::assertStringNotContainsString('<heavy>', $html);
        $page = \html_entity_decode($html, ENT_QUOTES);
        self::assertStringContainsString('"toolbar":["image","|","bold","italic"]', $page);
        self::assertSame(1, \substr_count($page, '"locale":"bn-BD"'));
        self::assertSame(1, \substr_count($page, '"Bold":"<heavy>"'));
        self::assertSame(1, \substr_count($page, '"Write":"লিখুন"'));
        self::assertSame(2, \substr_count($page, '"Italic":"Slant"'));
        foreach ([[], ['unknown'], ['bold', 'bold'], ['|', 'link'], ['link', '|'], ['link', '|', '|', 'bold']] as $layout) {
            try {
                $form->toolbar($layout);
                self::fail('Expected invalid toolbar to be rejected.');
            } catch (\InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        $form->editorLocale('bad/tag');
    }

    public function test_editor_seo_metadata_is_bound_as_separate_fields(): void
    {
        $forms = $this->shippedApplication()->boot()->container()->get(FormBuilder::class);
        $data = ['body' => '<p>Hello</p>', 'seo_title' => 'Tea', 'seo_description' => 'Green tea'];
        $form = $forms->create('article', Request::create('POST', '/', ['body' => $data]))
            ->richText('body', 'html')->seoMetadata()->editorTheme('news')->toolbar('full');
        self::assertSame($data, $form->validated());
        self::assertStringContainsString('"theme":"news"', \html_entity_decode($form->render(), ENT_QUOTES));
    }

    public function test_editor_options_are_per_field_and_local_saving_is_opt_in(): void
    {
        $forms = $this->shippedApplication()->boot()->container()->get(FormBuilder::class);
        $form = $forms->create('edit', Request::create('GET', '/'))
            ->richText('article', 'html')->toolbar('full')->imageLibrary('/images')->attachmentLibrary('/files')
            ->autosave(30, 'article-1')->templates()->readingTime()->wordCount(false)->height(500)
            ->blockEditing()->outline()->devicePreview()->contextMenu()
            ->richText('summary', 'html')->toolbar('basic');
        $page = \html_entity_decode($form->render(), ENT_QUOTES);
        self::assertStringContainsString('"height":500', $page);
        self::assertStringContainsString('"wordCount":false', $page);
        self::assertStringContainsString('data-image-library="/images"', $page);
        self::assertSame(1, \substr_count($page, '"autosave":30'));
        foreach (['blockEditing', 'outline', 'devicePreview', 'contextMenu'] as $feature) {
            self::assertSame(1, \substr_count($page, '"' . $feature . '":true'));
        }
        self::assertStringContainsString('"toolbar":"basic"', $page);
        $this->expectException(\LogicException::class);
        $form->richText('markdown')->autosave();
    }

    public function test_editor_retains_numbering_notes_comparisons_and_table_settings(): void
    {
        $html = '<h2 data-number="1.2">Tea</h2><p>Leaf<sup data-note="footnote">Fresh</sup>'
            . '<sup data-note="reference">Gardens</sup></p>'
            . '<div data-le="comparison"><img src="/a.png" alt="Before"><img src="/b.png" alt="After"></div>'
            . '<table data-layout="both"><tbody><tr><td data-formula="SUM"><p>12</p></td></tr></tbody></table>';
        self::assertSame($html, RichText::clean($html));
        self::assertSame('<h2>Tea</h2><sup>Note</sup><table><tr><td>1</td></tr></table>', RichText::clean(
            '<h2 data-number="bad">Tea</h2><sup data-note="other">Note</sup>'
            . '<table data-layout="bad"><tr><td data-formula="other">1</td></tr></table>',
        ));
    }

    public function test_editor_retains_layouts_spacing_links_and_table_styles(): void
    {
        $html = '<div data-le="columns-2"><div data-le="column"><p style="line-height: 1.5; margin-bottom: 12px">'
            . '<span style="font-family: Georgia; letter-spacing: 2px">Tea</span></p></div>'
            . '<div data-le="column"><figure><a href="/tea"><img src="/tea.webp" alt="Tea" style="width: 63%" data-frame="card"></a></figure></div></div>'
            . '<table><tbody><tr><td colwidth="150" style="border: 1px solid rgb(198, 212, 221); padding: 12px; vertical-align: middle">Tea</td></tr></tbody></table>';
        self::assertSame($html, RichText::clean($html));
        self::assertSame('<p>Tea</p>', RichText::clean('<div data-le="unsupported"><p style="line-height: 200; letter-spacing: 80px">Tea</p></div>'));
    }

    public function test_editor_preserves_custom_sizes_and_table_cell_colors(): void
    {
        $html = '<table><tbody><tr><th style="background-color: #edf2fa"><p>Title</p></th>'
            . '<td colspan="2" style="background-color: rgb(235, 204, 85)"><p><span style="font-size: 23px">Tea</span></p></td>'
            . '</tr></tbody></table>';
        $request = Request::create('POST', '/', ['body' => ['story' => $html]]);
        $forms = $this->shippedApplication()->boot()->container()->get(FormBuilder::class);
        self::assertSame($html, $forms->create('article', $request)->richText('story', 'html')->validated()['story']);
        foreach ([8, 9, 10, 37, 99, 100, 120] as $size) {
            $span = '<span style="font-size: ' . $size . 'px">Text</span>';
            self::assertSame($span, RichText::clean($span));
        }
        foreach (['7px', '121px', '10em', '-10px', '20.5px'] as $size) {
            self::assertSame('<span>Text</span>', RichText::clean('<span style="font-size: ' . $size . '">Text</span>'));
        }
    }

    public function test_editor_preserves_bounded_block_indentation(): void
    {
        $html = '<h2 style="margin-inline-start: 2rem">Heading</h2>'
            . '<p style="text-align: center; margin-inline-start: 4rem">Text</p>'
            . '<ul style="margin-inline-start: 12rem"><li>Item</li></ul>'
            . '<ol style="margin-inline-start: 6rem"><li>Item</li></ol>';
        self::assertSame($html, RichText::clean($html));
        self::assertSame('<p><span>Text</span></p>', RichText::clean(
            '<p style="margin-inline-start: 14rem"><span style="margin-inline-start: 2rem">Text</span></p>',
        ));
    }

    public function test_editor_link_options_survive_binding_and_only_supported_values_are_kept(): void
    {
        $forms = $this->shippedApplication()->boot()->container()->get(FormBuilder::class);
        $request = Request::create('POST', '/', ['body' => [
            'story' => '<a target="_blank" rel="UGC sponsored nofollow noreferrer nofollow other" href="https://example.org">Article</a>'
                . '<a href="/about" target="_blank">About</a><a href="/help" target="other" rel="nofollow">Help</a>',
        ]]);
        $expected = '<a href="https://example.org" target="_blank" rel="noopener nofollow noreferrer sponsored ugc">Article</a>'
            . '<a href="/about" target="_blank" rel="noopener">About</a><a href="/help" rel="nofollow">Help</a>';
        $form = $forms->create('article', $request)->richText('story', format: 'html');
        self::assertSame($expected, $form->validated()['story']);
        self::assertSame($expected, RichText::clean($expected));
    }

    public function test_html_editor_rejects_empty_articles_and_unsupported_formats(): void
    {
        $forms = $this->shippedApplication()->boot()->container()->get(FormBuilder::class);
        foreach (['<p><br></p>', '<p>&nbsp;</p>', '<img src="https://example.org/photo.png">'] as $empty) {
            $request = Request::create('POST', '/', ['body' => ['story' => $empty]]);
            $form = $forms->create('article', $request)->richText('story', 'html')->required()->bind();
            self::assertFalse($form->validate()->isValid());
            self::assertStringContainsString('aria-invalid="true"', $form->render());
        }
        self::assertSame('<p><span style="color: rgb(21, 117, 104); font-size: 20px">Tea</span></p>', RichText::clean('<p><span style="margin:20px; color: rgb(21, 117, 104); font-size: 20px">Tea</span></p>'));
        $this->expectException(\InvalidArgumentException::class);
        $forms->create('bad')->richText('story', 'unknown');
    }

    public function test_year_dropdown_offsets_are_independent_per_field(): void
    {
        $forms = $this->shippedApplication()->boot()->container()->get(FormBuilder::class);
        $form = $forms->create('dates', Request::create('GET', '/'))->method('GET')
            ->date('day')->dateTime('at')->yearRange(backward: 5, forward: 10)
            ->date('birthday')->yearRange(forward: 0)->time('start');
        $html = $form->render();
        self::assertSame(3, \substr_count($html, 'data-years-backward='));
        foreach ([[100, 100], [5, 10], [100, 0]] as [$before, $after]) {
            self::assertStringContainsString('data-years-backward="' . $before . '" data-years-forward="' . $after . '"', $html);
        }
        $this->expectException(\LogicException::class);
        $form->yearRange(1, 1);
    }

    public function test_year_dropdown_rejects_negative_offsets(): void
    {
        $forms = $this->shippedApplication()->boot()->container()->get(FormBuilder::class);
        $this->expectException(\InvalidArgumentException::class);
        $forms->create('dates')->date('day')->yearRange(backward: -1);
    }

    public function test_color_values_match_declared_formats_and_ranges(): void
    {
        $forms = $this->shippedApplication()->boot()->container()->get(FormBuilder::class);
        $make = static fn(string $format, string $color) => $forms->create('paint', Request::create('POST', '/', ['body' => ['tone' => $color]]))
            ->color('tone')->format($format)->required()->bind();
        foreach ([
            'hex' => ['#aAbB00', '#ABC', '#112233FF', '#12345g'],
            'hexa' => ['#15756800', '#157568', '#1234567', '#112233GG'],
            'rgb' => ['rgb(0, 255, 100)', 'rgb(0,256,0)', 'rgb(-1,0,0)', 'rgb(1,2,3,0.5)'],
            'rgba' => ['rgba(21,117,104,.8)', 'rgba(0,0,0,1.1)', 'rgba(0,0,0,-1)', 'rgb(0,0,0)'],
            'hsl' => ['hsl(360, 100%, 0%)', 'hsl(361, 100%, 0%)', 'hsl(120,50,50)', 'hsl(30,101%,0%)'],
            'hsla' => ['hsla(172.5, 70%, 27.3%, 0.8)', 'hsla(50,50%,100.1%,1)', 'hsla(50,50%,50%,2)', 'hsla(0,0%,0%)'],
        ] as $format => $values) {
            $valid = \array_shift($values);
            self::assertSame($valid, $make($format, $valid)->validated()['tone']);
            foreach ($values as $invalid) {
                self::assertFalse($make($format, $invalid)->validate()->isValid(), $invalid);
            }
        }
        foreach (['#15756800', '#157568CC', '#157568FF'] as $color) {
            self::assertSame($color, $make('hexa', $color)->validated()['tone']);
        }
    }

    public function test_color_controls_default_to_hex_and_support_alpha_and_palettes(): void
    {
        $forms = $this->shippedApplication()->boot()->container()->get(FormBuilder::class);
        $form = $forms->create('paint', Request::create('GET', '/'))
            ->color('plain')->color('accent')->alpha()->format('hex')->palette(['#123456', '#ABCDEF'])
            ->color('ink')->format('rgb')->alpha()
            ->color('paper')->alpha()->format('hsl')->alpha(false)
            ->fill(['accent' => '#157568']);
        $html = $form->render();
        foreach (['type="color" name="plain"', 'data-color="hex"', 'data-color="hexa"', 'value="#157568FF"', 'data-palette="#123456,#ABCDEF"', 'data-color="rgba"', 'data-color="hsl"'] as $part) {
            self::assertStringContainsString($part, $html);
        }
        $list = $forms->create('paint', Request::create('POST', '/', ['body' => ['tones' => ['#12345600', '#123456ff']]]))
            ->color('tones')->alpha()->repeatable(2);
        self::assertSame(['#12345600', '#123456ff'], $list->validated()['tones']);
        $this->expectException(\InvalidArgumentException::class);
        $form->palette(['invalid']);
    }

    public function test_grouped_options_preserve_ids_translation_and_disabled_rules(): void
    {
        $forms = $this->shippedApplication()->boot()->container()->get(FormBuilder::class);
        $choices = [
            0 => 'Other',
            'Fruit' => [1 => 'Apple', 2 => ['label' => 'Pear', 'disabled' => true]],
            'Old' => ['disabled' => true, 'options' => [3 => 'Plum']],
        ];
        $build = static fn(array $ids) => $forms->create('food', Request::create('POST', '/', ['body' => ['items' => $ids]]))
            ->translate(static fn(string $label): string => $label === 'Fruit' ? 'Fruit & "berries"' : $label)
            ->field(Field::int('items'), 'select')->options($choices)->multiple()->searchable()->bind();
        $form = $build(['0', '1']);
        self::assertSame(['items' => [0, 1]], $form->validated());
        $html = $form->render();
        foreach (['<option value="0" selected>Other', '<optgroup label="Fruit &amp; &quot;berries&quot;">', '<option value="1" selected>Apple', '<option value="2" disabled>Pear', '<optgroup label="Old" disabled>'] as $part) {
            self::assertStringContainsString($part, $html);
        }
        foreach (['2', '3', '4', 'Fruit'] as $invalid) {
            self::assertFalse($build(['1', $invalid])->validate()->isValid());
        }
        $this->expectException(\InvalidArgumentException::class);
        $forms->create('food')->select('item')->options(['A' => [1 => 'Apple'], 'B' => [1 => 'Tea']]);
    }

    public function test_dependent_and_remote_grouped_choices(): void
    {
        $forms = $this->shippedApplication()->boot()->container()->get(FormBuilder::class);
        $cities = ['BD' => ['Central' => ['DAC' => 'Dhaka']], 'NP' => ['Capital' => ['KTM' => 'Kathmandu']]];
        $build = static fn(string $id) => $forms->create('address', Request::create('POST', '/', ['body' => ['country' => 'BD', 'city' => $id]]))
            ->translate(static fn(string $s): string => 'Translated ' . $s)
            ->text('country')->select('city')->dependsOn('country', $cities)->bind();
        $form = $build('DAC');
        self::assertSame('DAC', $form->validated()['city']);
        self::assertStringContainsString('<optgroup label="Translated Central">', $form->render());
        self::assertStringContainsString('Translated Capital', $form->render());
        self::assertFalse($build('KTM')->validate()->isValid());

        $remote = static fn(string $id) => $forms->create('lookup', Request::create('POST', '/', ['body' => ['choice' => $id]]))
            ->select('choice')->options(['Fruit' => [1 => 'Apple'], 'Old' => ['disabled' => true, 'options' => [2 => 'Pear']]])
            ->remote('/items', static fn(string $value): bool => $value !== '3')->bind();
        self::assertSame(1, \substr_count($remote('1')->render(), 'value="1" selected'));
        self::assertFalse($remote('2')->validate()->isValid());
        self::assertFalse($remote('3')->validate()->isValid());
        self::assertSame('4', $remote('4')->validated()['choice']);
    }

    public function test_form_rejects_invalid_bound_data_and_never_redisplays_passwords(): void
    {
        $request = Request::create('POST', '/save', ['body' => ['name' => '', 'price' => '-5', 'status' => 'bad', 'day' => '2025-02-29', 'password' => 'private-value', 'email' => 'bad']]);
        $form = $this->shippedApplication()->boot()->container()->get(FormBuilder::class)->create('product', $request)
            ->text('name')->required()->number('price')->min(0)->select('status')->options([1 => 'Yes'])
            ->date('day')->password('password')->file('image')->required()->email('email')->bind();
        self::assertCount(6, $form->validate());
        self::assertStringNotContainsString('private-value', $form->render());
        self::assertStringContainsString('for="laika-product-password-0"', $form->render());
        self::assertStringContainsString('id="laika-product-password-0"', $form->render());
        self::assertStringContainsString('data-show-password="Show password" data-hide-password="Hide password"', $form->render());
        self::assertStringContainsString('aria-invalid="true"', $form->render());
        $this->expectException(SchemaException::class);
        $form->validated();
    }

    public function test_file_validation_and_explicit_media_attachment(): void
    {
        $temp = \tempnam(\sys_get_temp_dir(), 'ui-');
        self::assertIsString($temp);
        try {
            \file_put_contents($temp, 'sample attachment');
            $file = new UploadedFile($temp, 'note.txt', 'image/png', 17);
            $request = Request::create('POST', '/save', ['body' => ['name' => 'Tea', 'category' => '2', 'secret' => 'ignore', 'day' => '2024-02-29'], 'files' => ['document' => $file]]);
            $forms = $this->shippedApplication()->boot()->container()->get(FormBuilder::class);
            $form = $forms->create('product', $request)->text('name')->required()->field(Field::int('category'), 'radio')->options([2 => 'Food'])
                ->checkbox('active')->checked()->date('day')->file('document')->accept('text/plain')->required()->bind();
            self::assertSame(['name' => 'Tea', 'category' => 2, 'active' => false, 'day' => '2024-02-29'], $form->validated());
            $media = new MediaManager(Storage::fake(), new Config(['media' => ['disk' => 'local']]));
            $owner = new class extends Model {
                public function identity(): int
                {
                    return 7;
                }
            };
            self::assertSame([$form->attach('document', $media, $owner)], $media->attachments($owner));
            self::assertFalse($forms->create('a', $request)->file('document')->accept('image/*')->bind()->validate()->isValid());
            self::assertFalse($forms->create('b', $request)->file('document')->maxBytes(1)->bind()->validate()->isValid());
        } finally {
            \unlink($temp);
        }
    }

    private function table(Request $request): Table
    {
        $db = ConnectionManager::fromArray(['test' => ['dsn' => 'sqlite::memory:']])->connection();
        $db->execute('CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT, price INTEGER, active INTEGER, tenant INTEGER)');
        $db->execute("INSERT INTO products VALUES (1,'Tea <red>',55,1,1),(2,'Milk tea',35,1,1),(3,'Tea',12,0,1),(4,'Secret tea',23,1,2),(5,'=formula',25,0,1)");

        return $this->shippedApplication()->boot()->container()->get(DataTable::class)
            ->query($db->table('products')->where('tenant', 1), $request)
            ->name('products')->title('Products')->ajax()->template('components/table')
            ->column('id')->column('name')->searchable()->sortable()
            ->column('price')->sortable()->currency('BDT')->column('active')->badge()->format(static fn(mixed $v): string => $v ? 'Yes' : 'No')
            ->filter('active', [1 => 'On', 0 => 'Off'])
            ->action('Edit', '/edit/{id}', allows: static fn(array $row): bool => $row['id'] === 1)
            ->action('Remove', '/remove/{id}', 'POST')
            ->bulkAction('Archive', '/archive', static fn(array $row): bool => (bool) $row['active'])
            ->paginate(2)->export(['csv', 'pdf']);
    }

    public function test_table_renders_scoped_sorted_results_and_actions(): void
    {
        $table = $this->table(Request::create('GET', '/products?filter[active]=1&search=tea&sort=price&direction=desc'));
        self::assertSame([1, 2], \array_column($table->data()['rows'], 'id'));
        $html = $table->render();
        foreach (['table-body', '<table', 'data-laika-search', 'data-laika-all', 'aria-sort="descending"', 'Tea &lt;red&gt;', 'BDT 55.00', 'laika-badge', 'href="/edit/1"', 'action="/remove/2"', 'name="_token"', 'export=csv', 'export=pdf', 'formaction="/archive"'] as $part) {
            self::assertStringContainsString($part, $html);
        }
        self::assertStringNotContainsString('href="/edit/2"', $html);
        self::assertStringNotContainsString('Secret', $html);
        self::assertStringContainsString('Next', $this->table(Request::create('GET', '/products'))->render());
        $json = $this->table(Request::create('GET', '/products?page=2', ['headers' => ['Accept' => 'application/json']]))->respond();
        self::assertSame([3, 5], \array_column(\json_decode($json->body(), true, 512, JSON_THROW_ON_ERROR)['rows'], 'id'));
    }

    public function test_exports_keep_filters_and_ignore_pagination(): void
    {
        $table = $this->table(Request::create('GET', '/products?search=tea&export=pdf'));
        $rows = \iterator_to_array($table->exportRows());
        self::assertCount(4, $rows);
        self::assertSame(['3', 'Tea', 'BDT 12.00', 'No'], $rows[3]);
        self::assertStringStartsWith('%PDF-', $table->respond()->body());
        $csv = $this->table(Request::create('GET', '/products?export=csv'))->respond();
        self::assertSame('text/csv; charset=utf-8', $csv->header('Content-Type'));
        $data = '';
        \ob_start();
        \ob_start();
        try {
            $csv->send();
            $data = (string) \ob_get_contents();
        } finally {
            \ob_end_clean();
            $data .= (string) \ob_get_clean();
        }
        self::assertStringContainsString("'=formula", $data);
        self::assertStringNotContainsString('Secret', $data);
    }

    public function test_bulk_actions_recheck_scope_and_permissions(): void
    {
        $selected = fn(array $ids): array => $this->table(Request::create('POST', '/archive', ['body' => ['ids' => $ids]]))->selected('Archive');
        self::assertSame([1, 2], \array_column($selected(['1', '2']), 'id'));
        foreach ([['3'], ['4'], ['1', '5'], ['999']] as $ids) {
            try {
                $selected($ids);
                self::fail('Selection should have been denied.');
            } catch (HttpException $e) {
                self::assertSame(403, $e->status());
            }
        }
    }

    public function test_invalid_table_parameters_are_rejected(): void
    {
        foreach (['sort=active', 'page=0', 'direction=unknown', 'filter[active]=7', 'filter[tenant]=2', 'search[]=x', 'export=other'] as $query) {
            try {
                $this->table(Request::create('GET', '/products?' . $query))->respond();
                self::fail('Invalid parameter accepted.');
            } catch (HttpException $e) {
                self::assertSame(400, $e->status());
            }
        }
    }

    public function test_form_lists_model_conditions_and_method_overrides(): void
    {
        $forms = $this->shippedApplication()->boot()->container()->get(FormBuilder::class);
        $model = new class extends Model {
            public string $reference = 'ABC';
            public function identity(): int
            {
                return 1;
            }
        };
        $body = ['_method' => 'PATCH','reference' => 'replacement','private' => 'ignored','tags' => ['1','2'],'emails' => ['a@example.org','b@example.org'],'active' => '0','note' => 'ignored','country' => 'BD','city' => 'DAC','agent' => '7','at' => '2024-02-29T10:30','time' => '14:10','color' => '#1234ef'];
        $build = static fn(array $data) => $forms->create('account', Request::create('POST', '/edit', ['body' => $data]))
            ->model($model)->method('PATCH')->step('Start')->text('reference')->readonly()->text('private')->disabled()
            ->select('tags')->multiple(2)->options([1 => 'A',2 => 'B'])->searchable()->required()
            ->email('emails')->repeatable(2)->toggle('active')->text('note')->visibleWhen('active', 1)->required()
            ->step('Finish')->select('country')->options(['BD' => 'Bangladesh'])
            ->select('city')->dependsOn('country', ['BD' => ['DAC' => 'Dhaka']])
            ->select('agent')->remote('/agents', static fn(string $id, string $parent): bool => $id === '7' && $parent === 'BD', 'country')
            ->dateTime('at')->time('time')->color('color')->tab('Content')->richText('details')
            ->accordion('Photos')->file('photos')->multiple(3)->preview()->dropzone()->fieldset('More')->text('other')->length(2, 10)->bind();
        $form = $build($body);
        $values = $form->validated();
        self::assertSame('ABC', $values['reference']);
        self::assertSame(['1','2'], $values['tags']);
        self::assertSame($body['emails'], $values['emails']);
        self::assertArrayNotHasKey('private', $values);
        self::assertArrayNotHasKey('note', $values);
        foreach (['name="_method" value="PATCH"','data-section="step"','data-section="tab"','data-accordion','data-section="fieldset"','data-rich','data-preview','data-drop','name="photos[]"','minlength="2"','maxlength="10"','data-parent="country"','data-remote="/agents"','data-when="active"','data-repeat="2"','role="switch"'] as $text) {
            self::assertStringContainsString($text, $form->render());
        }
        foreach (['tags' => ['1','3'],'emails' => ['bad'],'active' => '1','city' => 'LON','agent' => '8','at' => '2025-02-29T10:30','time' => '25:99','color' => 'red'] as $key => $invalid) {
            $bad = $build([$key => $invalid] + \array_diff_key($body, ['note' => true]));
            self::assertFalse($bad->validate()->isValid(), $key);
            self::assertStringContainsString('aria-invalid="true"', $bad->render());
        }
        foreach (['PUT','PATCH','DELETE'] as $method) {
            self::assertTrue(Request::create('POST', '/', ['body' => ['_method' => $method]])->isMethod($method));
        }
        self::assertTrue(Request::create('POST', '/', ['headers' => ['Content-Type' => 'application/json'], 'body' => ['_method' => 'DELETE']])->isMethod('POST'));
        self::assertTrue(Request::create('POST', '/?_method=DELETE')->isMethod('POST'));
        self::assertTrue(Request::create('POST', '/', ['body' => ['_method' => 'GET']])->isMethod('POST'));
    }

    public function test_multiple_files_are_checked_individually(): void
    {
        $forms = $this->shippedApplication()->boot()->container()->get(FormBuilder::class);
        $file = new UploadedFile(__FILE__, 'test.php', 'text/plain', 1);
        $bad = new UploadedFile(__FILE__, 'test.php', 'text/plain', 1, UPLOAD_ERR_PARTIAL);
        $make = static fn(UploadedFile ...$files) => $forms->create('files', Request::create('POST', '/', ['files' => ['docs' => \array_values($files)]]))->file('docs')->multiple(2)->required()->bind();
        self::assertCount(2, $make($file, $file)->uploads('docs'));
        foreach ([[],[$file,$bad],[$file,$file,$file]] as $files) {
            self::assertFalse($make(...$files)->validate()->isValid());
        }
    }

    public function test_advanced_table_controls_and_scoped_totals(): void
    {
        $db = ConnectionManager::fromArray(['test' => ['dsn' => 'sqlite::memory:']])->connection();
        $db->execute('CREATE TABLE categories (id INTEGER, name TEXT, visible INTEGER)');
        $db->execute("INSERT INTO categories VALUES (1,'Drinks',1),(0,'Restricted',0)");
        $table = $this->table(Request::create('GET', '/products?column[name]=tea&from[price]=12&to[price]=40&size=1'))
            ->relationship('category', $db->table('categories')->where('visible', 1), 'active', 'name')
            ->computed('double', static fn(array $row): int => $row['price'] * 2)
            ->columnSearch()->numberRange('price')->pageSizes([1,2])->groupBy('active')->aggregate('price')
            ->action('Delete', '/delete/{id}', 'POST', confirm: 'Are you sure?')
            ->details(static fn(array $row): string => '<info>')->customize('user7')->stickyHeader()->autoRefresh(10)->printable()->crossPageSelection();
        $data = $table->data();
        self::assertSame(2, $data['total']);
        self::assertSame(47, $data['totals']['price'] ?? null);
        self::assertCount(1, $data['rows']);
        self::assertNull($data['rows'][0]['category']);
        self::assertSame(24, $data['rows'][0]['double']);
        self::assertSame('Drinks', \iterator_to_array($table->exportRows())[2][4]);
        foreach (['data-customize','data-sticky','data-print','data-selection="500"','data-refresh="10"','data-confirm="Are you sure?"','&lt;info&gt;','<tfoot>','Sum 47','scope="rowgroup"','name="column[name]"','name="size"'] as $text) {
            self::assertStringContainsString($text, $table->render());
        }
        $selected = fn(array $ids): array => $this->table(Request::create('POST', '/archive', ['body' => ['ids' => $ids]]))->bulkAction('Test', '/test')->crossPageSelection(4)->selected('Test');
        self::assertCount(3, $selected([1,2,3]));
        $this->expectException(HttpException::class);
        $selected([1,2,4]);
    }

    public function test_date_range_and_inline_edit(): void
    {
        $db = ConnectionManager::fromArray(['test' => ['dsn' => 'sqlite::memory:']])->connection();
        $db->execute('CREATE TABLE events (id INTEGER, day TEXT)');
        $db->execute("INSERT INTO events VALUES (1,'2026-01-01'),(2,'2026-01-02 23:59:00'),(3,'2026-01-03')");
        $table = $this->shippedApplication()->boot()->container()->get(DataTable::class)
            ->query($db->table('events'), Request::create('GET', '/?from[day]=2026-01-02&to[day]=2026-01-02'))
            ->column('id')->column('day')->editable('/events/{id}')->dateRange('day');
        self::assertSame([2], \array_column($table->data()['rows'], 'id'));
        self::assertStringContainsString('action="/events/2"', $table->render());
        foreach (['size=999','column[active]=x','from[price]=text','to[day]=2026-02-30','from[price][]=1'] as $input) {
            try {
                $this->table(Request::create('GET', '/?' . $input))->columnSearch()->numberRange('price')->dateRange('day')->data();
                self::fail('Bad filter accepted');
            } catch (HttpException $error) {
                self::assertSame(400, $error->status());
            }
        }
    }

    public function test_xlsx_text_cells_and_scope(): void
    {
        if (!\class_exists(\ZipArchive::class)) {
            self::markTestSkipped('Requires ext-zip');
        }
        $file = \tempnam(\sys_get_temp_dir(), 'sheet');
        self::assertIsString($file);
        try {
            $response = $this->table(Request::create('GET', '/?export=xlsx'))->export(['xlsx'])->respond();
            \file_put_contents($file, $response->body());
            $zip = new \ZipArchive();
            self::assertTrue($zip->open($file));
            $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
            self::assertIsString($xml);
            self::assertTrue((new \DOMDocument())->loadXML($xml));
            self::assertStringContainsString('>=formula</t>', $xml);
            self::assertStringNotContainsString('Secret', $xml);
            self::assertStringNotContainsString('<f>', $xml);
            $zip->close();
        } finally {
            \unlink($file);
        }
    }
}
