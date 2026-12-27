# Forms and data tables

For method signatures, parameters and return types, see the
[forms, tables and editor API reference](../reference/forms-and-tables.md).

Open `/forms` in the starter app to try eight working examples. The gallery
uses sample data and discards form submissions. The local editor's image
library saves uploads immediately. The form definitions live in
`modules/Example/Forms/FormGallery.php`.

## Table gallery

Open `/tables` and choose a section in the sidebar. Try **Low stock** under
Search and filters, or change an item's price under Inline editing and undo
the change. The twelve examples live in
[TableGallery.php](../../modules/Example/Tables/TableGallery.php). Each request
creates an in-memory PDO SQLite inventory. Edits, ordering, duplication,
archive, restore and one level of undo use the current session. No application
database is touched. The live example simulates changing stock every five
seconds. The scrolling example generates 2,000 rows for demonstration.

## Remove the Example module

The gallery is enabled on a fresh install. To turn it off locally, run
`php laika module:disable Example`. Run `php laika module:enable Example`
to bring it back. See [module activation](../reference/modules.md#switch-installed-modules-from-the-cli)
for deployments that disable runtime overrides.

To remove the gallery permanently, omit `modules/Example/` from your application
and run `php laika cache:clear` if you use cached discovery or templates.
Check that the welcome page loads without gallery links and that `/forms` and `/tables`
return 404. All thirteen example routes disappear together. The form and table
builders, rich text editor, shared layout and framework logo remain available.

Gallery uploads, metadata, browser drafts and shared revisions remain in
their respective stores. Check for other references before deleting any files.

Inject `App\Engine\Presentation\FormBuilder` and `App\Engine\Presentation\DataTable`
in a handler. Call `create()` or `query()` for each component. Builders use
the current HTTP request. Pass a request explicitly as the second argument
when rendering in tests. Give each component on a page a distinct name.

## Admin and client pages with multiple builders

Both builders work in [registered themes](../reference/templates.md#register-a-theme)
such as `templates/admin/office/` and `templates/client/shop/`. Register
`admin/office` and `client/shop` and set the appropriate route theme. Load
`laika-ui.css` and the `laika-ui.js` ES module once in each layout.
Tables inherit the template's `color-scheme`. Set `color-scheme: light` on
the page for a light table even when the device prefers dark colors.

Create each form and table separately. Render them as siblings in Twig.

<!-- {% raw %} -->
```twig
{{ profileForm|raw }}
{{ passwordForm|raw }}
{{ ordersTable|raw }}
{{ invoicesTable|raw }}
```
<!-- {% endraw %} -->

Pass only builder-rendered HTML to `raw`. Use distinct form names and
actions, for example `create('profile')->action('profile.save')` and
`create('password')->action('password.save')`. Bind and validate the submitted
form only. Keep each table outside the forms because a table can have its
own search and action forms.

For independent pagination and filtering, use `name('orders')->endpoint('orders.list')->preset('modern')`
and `name('invoices')->endpoint('invoices.list')->preset('modern')`.
Each named GET route returns its own `$table->respond()`. AJAX replaces only
the matching section. Table names identify components in the DOM. A shared
request still supplies the same `search`, `page` and `sort` query parameters
to each builder, so use a clean initial page request or pass separate
requests when prefiltering tables.

## Named routes

Register routes in your module and pass their names to the builders. If
the application changes the path, the same form and table definitions still
work. For example, with your product handlers registered on the collector:

```php
$routes->get('/products', [Products::class, 'index'])->name('products.index');
$routes->post('/products', [Products::class, 'store'])->name('products.store');
$routes->get('/products/{id}/edit', [Products::class, 'edit'])->name('products.edit');
$routes->patch('/products/{id}', [Products::class, 'update'])->name('products.update');
$routes->delete('/products/{id}', [Products::class, 'delete'])->name('products.delete');
$routes->patch('/products/{id}/name', [Products::class, 'rename'])->name('products.rename');
$routes->post('/products/archive', [Products::class, 'archive'])->name('products.archive');
```

A form action takes the route name and an optional parameter map. For example,
`->action('products.update', ['id' => 42])` generates the URL and selects
PATCH. The router handles constraints, encoding, the installation prefix and
extra query parameters. A path beginning with `/` is still accepted as written.
When constructing a builder manually, pass the active router as `router:`.
The application container supplies it automatically.

## Build a form

```php
use App\Engine\Http\Request;
use App\Engine\Http\Response;
use App\Engine\Presentation\FormBuilder;
use App\Engine\Schema\Field;

final class ProductPage
{
    public function __invoke(FormBuilder $forms, Request $request): Response
    {
        $form = $forms->create('product', $request)
            ->action('products.store')->grid(2)->ajax()
            ->text('name')->label('Product name')->required()->length(2, 100)
            ->number('price')->min(0)->required()
            ->field(Field::int('category_id'), 'select')->options([1 => 'Tea', 2 => 'Coffee'])
            ->radio('status')->options(['draft' => 'Draft', 'live' => 'Live'])->required()
            ->textarea('description')->rows(4)->span(2)
            ->date('available_on')
            ->file('image')->accept('image/jpeg,image/png')->maxBytes(2_097_152)
            ->checkbox('active')->checked()
            ->submit('Save product');

        return (new Response($form->render()))->withContentType('text/html');
    }
}
```

This returns an HTML fragment. Render it in your page layout for the default
styling and AJAX behavior. Use `fill($values)` to prefill an edit form.
Password and file values are never redisplayed. A local action path begins
with `/`. Include the installation prefix when serving under a subdirectory.

| Control | Options |
|---|---|
| `text`, `email`, `password`, `hidden`, `textarea` | `length(2, 100)`, `placeholder('…')`, `rows(5)` for a textarea |
| `integer`, `number` | `min(0)` and `max(100)`. Numbers allow fractions. |
| `date` | Native date input and calendar validation of YYYY-MM-DD |
| `radio`, `select` | `options($valueToLabel)`. Values are strings by default. Use `field(Field::int(...), 'select')` for integer keys. |
| `checkbox` | `checked()` prefills true. Unchecked submission binds false. |
| `file` | POST multipart encoding, `accept()` and `maxBytes()`. Use MIME types for content checks. Extension rules only check the supplied name. |

Chain options after the field they configure. The convenience methods create
optional controls. Add `required()` when a value is mandatory. On a boolean
field this requires presence, so enforce consent separately with a schema
check if the value must be true. `field()` preserves the supplied Field rules.
`fromSchema($schema)` builds a form from existing scalar fields.
`schema()` returns the scalar contract. File controls use the upload validator.

### Search inside a dropdown

Add `searchable()` to a select, or use `remote()` for server results.
Open the dropdown to focus its search box. Plain selects keep their native
controls. No additional PHP methods or JavaScript initialization are needed.

```php
$form->select('products')->multiple(5)->options($products)->searchable()
    ->select('region')->options($regions)
    ->select('place')->placeholder('Select a place')
        ->remote('places.index', $canChoosePlace, 'region');
```

- Type to filter, use the arrow keys to highlight a result, press Enter
  to select it, or Escape to close. The clear button removes the selection.
  In a multi-select, use the × on a tag to remove just that item.
- Local search ignores case and accents: `zoe` finds `Zoé`, and `Zoé` finds
  `Zoe`. Remote endpoints receive the term as typed and do their own matching.
- Remote queries run on open and as you type. The dropdown shows loading,
  empty and error messages. Changing a parent clears the dependent selection.
  Selected values survive searches that return different results.
- In `/forms#choices`, select Dhaka, open Place and type `gul` to see
  Gulshan. Search Shopping list for `Fruit` to try group filtering and tags.
- Keep `laika-select.js` beside `laika-ui.js` when publishing assets.
  The original select handles validation and submission. Without JavaScript,
  users can choose from the options rendered by PHP.

### Grouped select options

Use a nested map for a native `<optgroup>`. Mix groups and individual
options in the same select. The group key is the label. Only option IDs
are submitted, so each ID must be unique across the select.

```php
$form->select('products')->options([
    0 => 'Other',
    'Fruits' => [
        1 => 'Apple',
        2 => ['label' => 'Mango', 'disabled' => true],
    ],
    'Vegetables' => [3 => 'Carrot', 4 => 'Potato'],
    'Seasonal' => ['disabled' => true, 'options' => [5 => 'Pumpkin']],
])->searchable()->multiple(4);
```

Omit `multiple()` for a single choice. Local search matches group names and
option labels. A matching group shows all its choices. Use `translate()`
to translate both levels. Each parent in `dependsOn()` accepts the same
map. The server checks submitted IDs against enabled choices for the
current parent. HTML supports one level of grouping.

Remote endpoints can return the same shape as JSON. Translate labels and
match the `search` term against group and option names in the endpoint.

```json
{
    "Fruits": {"1": "Apple", "2": {"label": "Mango", "disabled": true}},
    "Seasonal": {"disabled": true, "options": {"5": "Pumpkin"}}
}
```

The remote validation callback must reject unavailable or disabled IDs,
including those outside the initial PHP options. Search results are
temporary and the server cannot rely on browser state for validation.

### Submit and attach

Reuse the same form definition in the POST handler. Apply the application's
authorization and CSRF protection to the route. POST forms include a CSRF
token. GET forms omit it and are for read-only operations.

```php
$form->bind();
if (!$form->validate()->isValid()) {
    return (new Response($form->render(), 422))->withContentType('text/html');
}
$values = $form->validated();
$product = $products->create($values); // Application repository
$attachmentId = $form->attach('image', $media, $product, thumbnail: 320);
return new \App\Engine\Http\JsonResponse(['message' => 'Product saved']);
```

`bind()` replaces prefilled values with declared inputs from the request.
Empty strings count as absent. `validated()` binds if needed and throws
`SchemaException` on invalid input. `upload('image')` returns a validated
`UploadedFile` or null. `attach()` uses an injected `MediaManager`, returns
the attachment ID or null and requires a saved model and a private disk.
See [media setup](engine-services.md#media). An application decides how to
handle a storage failure after saving a record.

## Build a table

Start with an authorized, unpaginated query. Put a unique ID in the first
column. The component uses it to break sorting ties and identify selected
rows. The column list determines which values are returned to the browser.

```php
$table = $tables->query($query, $request)
    ->name('products')->title('Products')->endpoint('products.index')->ajax()
    ->column('id', 'ID')->sortable()
    ->column('name', 'Product')->searchable()->sortable()
    ->column('price')->currency('BDT')->sortable()
    ->column('active', 'Status')->badge()
        ->format(static fn($value, $row) => $value ? 'Active' : 'Inactive')
    ->filter('active', [1 => 'Active', 0 => 'Inactive'])
    ->action('Edit', 'products.edit', allows: $canEdit)
    ->action('Delete', 'products.delete', allows: $canDelete)
    ->bulkAction('Archive', 'products.archive', $canEdit)
    ->paginate(20)->export(['csv', 'pdf']);

return $table->respond();
```

Each permission callback receives a row and returns a boolean. For instance,
`$canEdit = fn(array $row): bool => $authorizer->allows($actor, 'products.edit', $row);`
Define the capabilities and policies in the application. The callbacks
control the buttons. Check permissions again in each action handler.
Named row actions use the registered method. GET renders a link. POST, PUT,
PATCH and DELETE render CSRF-protected forms with a method override when
needed. Bulk actions require POST.

Row actions and inline edits fill each named path parameter from the column
of the same name. Other columns stay out of the URL. To bind a differently
named column or a fixed value, pass `parameters`. For a route declaring
`{shop}` and `{product}`, use this mapping.

```php
$table->action('Edit', 'shop.products.edit', allows: $canEdit,
    parameters: ['shop' => $shopId, 'product' => '{id}']);
```

Use `parameters` for fixed values on table endpoints, bulk actions, remote
selects and editor libraries too. Existing local row paths still support
URL-encoded column placeholders.

For a bulk POST, rebuild the same table with the current actor and scoped
query. Call `$rows = $table->selected('Archive');` before applying a change.
It checks the submitted `ids[]` against the scoped query, limits the selection
to the largest configured page size by default and checks every row with the callback. One
missing or denied ID rejects the whole selection. The application executes
the write. Use an appropriate transaction and recheck any mutable conditions.

### Query parameters and outputs

```text
/products?search=tea&filter[active]=1&sort=price&direction=desc&page=2
```

Search uses SQL LIKE across searchable columns. Filters use exact matches.
Only explicitly sortable columns are accepted. Page size defaults to 25 and
can range from 1 to 100. One endpoint per table keeps query parameters
independent when multiple tables share a page.

| Method | Result |
|---|---|
| `render()` | HTML fragment with controls, table and navigation |
| `data()`, `json()` | Array or JSON response with total, page, perPage and raw rows |
| `csv()` | Streamed CSV attachment with headers and spreadsheet formula escaping |
| `pdf()` | Buffered PDF attachment using the [PDF engine](engine-services.md#pdf-reports) |
| `respond()` | HTML response, JSON for `Accept: application/json` or an enabled CSV, XLSX or PDF export |

Exports contain every filtered row in the current sort order. Formatters
produce plain text for HTML and exports. Use a narrow query for PDFs.
Consider queued transfers for large data sets. The `export()` list controls
the links and `respond()` dispatch. Direct calls to `csv()`, `xlsx()` or `pdf()` are
explicit export operations. Authorize downloads in the application.

## Styling, templates and JavaScript

The default layout includes the stylesheet and vanilla JavaScript. In a
custom Twig layout, add these assets once.

<!-- {% raw %} -->
```twig
<link rel="stylesheet" href="{{ view.asset().core('css/laika-ui.css') }}">
<script type="module" src="{{ view.asset().core('js/laika-ui.js') }}"></script>
```
<!-- {% endraw %} -->

- `grid(2)` and `span(2)` support 1 to 12 columns and collapse on narrow screens.
- `theme('bootstrap')` or `theme('tailwind')` sets class names. Supply the
  corresponding framework CSS and include the component class names when
  building Tailwind. The default theme is `native`. Override classes with
  `classes(['button' => 'btn btn-success'])` and use `css()` on an individual
  field or column.
- `translate()` uses the template translator for labels and messages. Pass
  a closure to supply your own translations. Use `icons($icons)` with the
  enabled Icons factory, then `fieldIcon('ui:search')`, `submit('Save', 'ui:check')`
  or an action's `icon` argument.
- `template('components/form')` receives `grid`, the `fields` map and `errors`.
  `fieldTemplate('components/field')` receives `name`, `label`, `input` and
  `error`. `template('components/table')` receives `controls`, `table`,
  `pagination` and `data`. These are the engine's defaults: create the same file under `templates/components/` to replace one. See the [Twig examples](../../engine/Template/Defaults/components/form.twig).
  A PHP view can use `<?= $grid ?>` or `<?= $controls, $table, $pagination ?>`.
  Only print framework-generated markup directly. Escape values from the
  data and error arrays.
- `ajax()` enables live search, sorting, paging, filter changes and form
  submission. Serve a matching named HTML fragment or a page containing
  that fragment. A 422 form response can include field errors. JSON responses
  may include a `message` for the output area. Listen for `laika:updated`,
  `laika:success` and `laika:error` on the document. Row and bulk writes
  use regular forms. Without JavaScript use the Apply button, navigation
  links and individual selection boxes.

## Advanced forms

Build the same definition for the initial view and the write handler. Supply
an authorized model to populate matching field names. The application decides
which validated values to save.

```php
$form = $forms->create('product', $request)
    ->model($product)->action('products.update', ['id' => $product->identity()])->grid(2)
    ->step('Basics')
    ->text('sku')->readonly()
    ->text('source')->disabled()
    ->select('tags')->options($tags)->multiple(6)->searchable()
    ->select('country')->options(['BD' => 'Bangladesh', 'NP' => 'Nepal'])
    ->select('city')->dependsOn('country', [
        'BD' => ['DAC' => 'Dhaka'], 'NP' => ['KTM' => 'Kathmandu'],
    ])
    ->select('agent')->remote('agents.options', $canAssign, 'country')
    ->toggle('scheduled')
    ->dateTime('publish_at')->visibleWhen('scheduled', 1)->required()
    ->step('Details')
    ->time('closing_time')->color('accent')
    ->email('contacts')->repeatable(5)
    ->richText('description')->span(2)
    ->file('photos')->multiple(4)->accept('image/png,image/jpeg')
        ->maxBytes(2097152)->dropzone()->preview()
    ->submit('Update');
```

- Each `step()`, `tab()`, `fieldset()` or `accordion()` starts a section
  containing subsequent fields up to the next section. Use `grid` in custom
  templates to retain sections. The wizard submits all steps together.
- `model()` reads model attributes. `readonly()` uses the server's prefilled
  value. Disabled and inactive conditional fields are omitted from validated
  values. Declare the controlling scalar field first. Use 1 or 0 for a toggle.
- `multiple()` on a select returns a list. `repeatable()` repeats one scalar
  input, such as an email address. Blank repeats are discarded. Limits range
  from 2 to 100. Use `uploads('photos')` to get all validated files and call
  `$media->attach($product, $file)` for each one. Single-file helpers use
  the first file. PHP's upload and POST limits still apply.
- `remote()` sends a same-origin GET with `search` and, for a dependent
  field, `parent`. Return a JSON object mapping IDs to labels, for example
  `{"7":"Nasrin"}`. Supply initial labels with `options()`. Authorize the
  lookup endpoint and supply a closure `$canAssign(string $id, string $parent): bool`
  that checks each submitted ID in the current user's scope. An independent
  lookup receives an empty parent string. Use `dependsOn()` for a local map
  whose entire contents can be shown to the browser.
- Dates and times use local minute precision, for example `2026-12-14T09:30`
  and `17:00`. Colors default to six-digit HEX. See [color controls](#color-controls).
- Browser checks cover required inputs, numeric bounds, text lengths, email,
  date and time controls, choice lists, file sizes and selection limits.
  Keep server validation for all submissions, including PHP callbacks,
  regular expressions, remote permissions and file content checks.
- `richText()` provides a Markdown toolbar. To integrate an editor, listen
  for the bubbling `laika:editor` event before the UI module starts, call
  `preventDefault()` and attach the editor to `event.target`. Keep the
  textarea value synchronized. Escape or sanitize rendered content.
- PUT, PATCH and DELETE use POST with a hidden `_method`. Register the
  target route for the intended verb and apply CSRF and authorization there.
  See [upgrading](../../UPGRADING.md#form-method-overrides).

Dynamic controls require the UI script. Without it, steps and tabs display
together and forms submit normally. Supply initial choices when a remote
lookup needs a non-JavaScript fallback.

## Visual rich text editor

### Start with one field

In an existing FormBuilder form, add this field and open the page. Choose
**All commands**, search for **Equation**, then select **Apply**. Switch to
**Preview** to see the rendered formula. You can also try this in the local
demo at `/forms#editor`.

```php
$form->richText('story', format: 'html')
    ->label('Article')
    ->editorPreset('article');
```

The editor works without a database or a Node process. Your application
decides where to store the submitted HTML. Use `$form->bind()->validated()`
in your submission handler and save the filtered `story` value.

| I want to | Where to start | What I need |
|---|---|---|
| Change toolbar buttons or language | [Commands and drafts](#editor-commands-and-drafts) | An HTML field |
| Insert a formula, drag a block or export Word | [Document tools](#document-tools) | **All commands** on a full or custom toolbar |
| Upload, search or edit images | [Image library](#editor-image-library) | A library endpoint, PHP GD and writable storage for the built-in library |
| Use an existing media service | [Custom image providers](#custom-image-providers) | A JavaScript adapter for your service |
| Use a textarea without FormBuilder | [Standalone mounting](#editor-presets-and-standalone-mounting) | A textarea and the editor module |
| Add a command, shortcut or reusable block | [Extending the editor](#extending-the-editor) | A listener registered before mounting |
| Share drafts and review changes | [Collaboration](#shared-editor-collaboration) | A SQL connection, migrations and authorized users |
| Sync open editors automatically | [Live editing](#optional-live-editing) | Collaboration and a saved revision |
| Receive faster updates | [WebSocket relay](#websocket-updates-and-offline-work) | Live editing and the optional Node service |
| Send mention alerts | [Notifications](#mentions-notifications-and-review) | An application directory and your chosen delivery channels |
| Display a saved article | [Publishing](#publishing) | Filtered HTML, the stylesheet and article module |

### Add a summary tab

Use HTML mode for an article with a formatted body and a plain-text summary.
The gallery at `/forms#editor` validates the article without publishing it.
It keeps drafts in your browser and saves uploaded files separately.

```php
$form->tab('Content')
    ->richText('story', format: 'html')->label('Article')->rows(12)->required()
    ->tab('Summary')
    ->textarea('summary')->rows(3)->length(null, 160);
```

Switch tabs with the arrow keys, Home or End. **Write** supports headings,
font sizes, colors, highlighting, alignment, lists, quotes, code, links,
images and tables. Select a table cell to edit rows, columns or merged cells.
Use **HTML** to edit the markup and **Preview** to check the result. Switching
modes can normalize the markup and discard unsupported formatting.

Select text and type a whole number from 8 to 120 in **Size**. Press Enter
or leave the field to apply the pixel size. Use the arrow for presets, or
choose **Default** to clear the size. Escape discards an unfinished edit.

Choose **Insert table** and select a rectangle on the grid or enter dimensions
up to 50 rows and 20 columns. You can turn off the first header row.
Click a cell to display the table controls.

- **Rows** and **Columns** insert on either side of the selection or delete it.
- **Headers** toggles the first row, first column or selected header cells.
- In the full toolbar, drag a column edge to resize it. Choose **Table**
  for border color, style, width, cell padding, vertical alignment, striped
  presets, sorting and CSV export. Sorting uses the active column and keeps
  a full header row in place. Split merged cells before sorting.
- Drag across adjacent cells to merge them. Select a merged cell to split it.
- The paint bucket sets the selected cells' background color. The eraser clears it.
- **Remove table** deletes the whole table. Use **Undo** to restore it.

**Indent** and **Outdent** move selected paragraphs and headings in 2rem steps
up to six levels. In a list, **Indent** nests an item under its preceding
sibling. On the first item it moves the whole list. **Outdent** reduces
the list margin first, then lifts the selected items one level.

Select text and choose **Link** to insert a link, or place the cursor inside
an existing link and choose **Link** to edit its settings. Use HTTP or HTTPS
links or paths such as `/about`. Links open in the current tab by default.
**Open in a new tab** sets `target="_blank"` and adds `noopener` automatically.
Combine `nofollow`, `noreferrer`, `sponsored` and `ugc` as needed.

Images use site paths such as `/images/cover.jpg`. To browse or upload images,
configure the [image library](#editor-image-library).

In the submission handler, use `$values = $form->bind()->validated();`.
Store `$values['story']` as HTML. Binding filters tags, attributes, URLs
and styles before validation, and a paragraph containing only whitespace
or a line break fails the required check. Reading the raw request or using
`schema()` alone bypasses this filtering. Use the filtered HTML only in an
HTML body context. The default `richText('story')` still uses Markdown.

The UI module loads the self-hosted editor only for HTML fields. Without
JavaScript the field is a plain HTML textarea. Deploy `public/assets/js/laika-editor.js`,
its adjacent license file, `public/assets/js/laika-transfers.js`,
`public/assets/js/laika-render.js`,
`public/assets/js/laika-article.js` and `public/assets/css/laika-editor.css` with the
UI assets. These are filesystem paths. The framework serves them under
`/assets/core/` by default. Node is needed for rebuilding, browser tests
and the optional WebSocket relay. To rebuild from the project root, run

```bash
cd tools/editor
npm ci --ignore-scripts --no-audit --no-fund
npm run build
```

### Editor release checks

Run from the project root after installing Composer dependencies and
building the editor. The release suite requires PHP CLI with PDO SQLite,
Node.js 22 or newer, and loopback access.

```bash
npm --prefix tools/editor test
tools/editor/node_modules/.bin/playwright install --with-deps --only-shell chromium firefox webkit
npm --prefix tools/editor run test:release -- chromium
npm --prefix tools/editor run test:release -- firefox
npm --prefix tools/editor run test:release -- webkit
vendor/bin/phpunit tests/Unit/Database/CollaborationStoreTest.php
```

Each engine runs the shipped editor, including Bengali labels, basic and full toolbars,
custom controls, dialogs and a 1,000-paragraph edit. Timings cover mount, input
synchronization, two animation frames and mode switching. Compare runs on the
same machine. The test verifies that incremental HTML matches full serialization.
The release suite also mounts a standalone document editor, renders math
and highlighted code, inserts a block, applies a page layout, inspects an
exported DOCX and uploads an edited image through a custom provider.
Two isolated browser contexts edit separate paragraphs against the real
`EditorEndpoint` with fixture identities and temporary SQLite storage.
The test checks WebSocket refresh messages and reconnects after an offline
edit. The database test also runs against each configured [scratch database](../../tests/Support/TestDatabases.php).
It creates and drops the collaboration table. Use disposable databases only.

The CI Editor job scans the editor and four dialogs with axe-core, checks
keyboard focus after Escape, and tests touch input using Pixel 7 and iPhone 13
emulation. The Safari job opens the local smoke page directly in Safari on
macOS and waits for the page to report its results. To repeat it on a Mac,
run `npm --prefix tools/editor run test:browser -- safari`. Keep the Safari
tab visible until the command finishes, then close the tab.

For the S3 integration check, install the test server separately. The fixture
starts a loopback service with a temporary bucket, verifies the stored original
and thumbnail, replaces the image at its existing URL and deletes both objects.
It needs GD and SimpleXML.

```bash
test_dir=$(mktemp -d)
npm install --prefix "$test_dir" --ignore-scripts --no-audit --no-fund s3rver@3.7.1
NODE_PATH="$test_dir/node_modules" npm --prefix tools/editor run test:storage
```

Before a device release, open `/forms#editor` on an Android phone and iPhone.
Check selection handles, typing with the onscreen keyboard, scrolling the
toolbar, rotating with a dialog open and returning to Write from Preview.
On an authorized staging site, exercise image selection from the camera roll,
upload, replacement and deletion using a disposable image. Check keyboard
navigation and screen reader announcements for the toolbar and dialogs.

## Editor commands and drafts

```php
$form->richText('story', format: 'html')
    ->toolbar('full')
    ->blockEditing()->outline()->devicePreview()->contextMenu()
    ->height(500)
    ->autosave(30, key: 'author-' . $authorId . '-article-' . $articleId)
    ->wordCount()->readingTime()->templates();
```

The default HTML toolbar is **full**. Choose `toolbar('basic')` for a
smaller set of controls. Toolbar choices affect the UI, not the set of HTML
tags accepted by the server. Height accepts 100–2000 pixels and the editing
area also respects viewport limits. Reading time estimates 200 words per minute.

For a custom layout, pass an ordered list and use `|` between groups.
Choose the interface language independently for each HTML field.

```php
$form->richText('story', format: 'html')
    ->toolbar(['undo', 'redo', '|', 'heading', 'size', '|', 'bold', 'italic', 'link', 'image'])
    ->editorLocale('bn-BD', ['Image' => 'ছবি যোগ করুন']);
```

Available controls are case-sensitive. Use each at most once. Empty lists,
unknown names and empty groups raise `InvalidArgumentException`.

| Group | Controls |
| --- | --- |
| History and text | `undo`, `redo`, `heading`, `size`, `typography` |
| Formatting | `bold`, `italic`, `underline`, `strike`, `subscript`, `superscript`, `color`, `highlight`, `clear` |
| Layout | `left`, `center`, `right`, `justify`, `bulletList`, `orderedList`, `indent`, `outdent` |
| Blocks | `quote`, `code`, `codeBlock`, `divider`, `link`, `unlink`, `image`, `table`, `find`, `insert` |

Custom layouts keep the full command palette and keyboard shortcuts.
The floating selection bar shows the chosen formatting actions and any
enabled comment action. Enforce permissions separately on the server.

English is the default. Bengali (`bn` and regional variants) covers editor
controls, dialogs, help, status messages, built-in template prompts and preview
controls. Server and plugin messages without a catalog entry use their original text. Supply plain-text overrides keyed by the English label
for any locale. Overrides take priority over the form's `translate()` callback,
then the built-in catalog and finally the original English text.
The editor leaves article text, filenames and submitted option values intact.

### Extending the editor

Register a listener before the UI module mounts the field. Each field gets
fresh options. Only install trusted application code. The full preset and
ordered toolbars include the command palette.

```php
$form->richText('story', 'html')->editorTheme('news')->seoMetadata();
```

```js
document.addEventListener('laika:editor:configure', ({ detail }) => {
    if (detail.input.name !== 'story') return;
    detail.blocks.Signature = '<p>Regards,</p><p>The team</p>';
    detail.commands.push({
        label: 'Byline',
        toolbar: true,
        slash: true,
        action: ({ insert }) => insert('<p><strong>By our correspondent</strong></p>')
    });
    detail.shortcuts['Mod-Shift-k'] = ({ editor }) => editor.chain().focus().toggleCode().run();
});
```

Commands receive `editor`, `input`, `root` and `insert(html)`. The insert helper
cleans markup. Commands default to both a toolbar button and an entry under
Insert. Blocks appear in the slash palette. Shortcut keys use `Mod` for Ctrl
or Command, then `Alt`, `Shift` and a lowercase key. Omit unused modifiers.
Browser and operating system shortcuts can take precedence.

Add compatible Tiptap extensions to `detail.extensions` during configuration.
Test with the versions in `tools/editor/package.json`. Custom nodes must use
markup supported by both editor and server sanitizers to survive round trips.
The bubbling `laika:editor:ready`, `laika:editor:change` and
`laika:editor:destroy` events expose `detail.editor`, `detail.root` and
`detail.input`. Use the destroy event to clean up application listeners.

```css
.laika-editor[data-editor-theme="news"] {
    --le-accent: #205680;
    --le-tint: #e3eff8;
}
```

### Workspace options

These four HTML editor options are independent and off by default.

- `blockEditing()` adds a six-dot handle in Write. Drag to reorder a block,
  or click the handle to move, copy, duplicate or remove it. Tables, lists
  and multi-column layouts move as a unit. **Block style** changes the
  background and spacing below a paragraph or heading.
- `contextMenu()` opens block actions on right-click. Images offer **Edit
  image** and table cells offer **Insert row below**. Hold Shift or select
  text to keep the browser menu. With either block option enabled, press
  Alt+F10 in the article to open actions for the current block. Use the
  arrow keys, Enter and Escape to navigate, choose and dismiss actions.
- `outline()` adds **Document outline** in Write. Select a heading to jump
  to it. The outline follows heading changes and closes after navigation on
  small screens.
- `devicePreview()` adds **Fit editor**, **Mobile** (390 px), **Tablet**
  (768 px) and **Desktop** (1280 px) to Preview. These set the article
  width. Scroll horizontally for wider layouts or expand the editor.
  Browser viewport media queries still follow the actual window.

Use **All commands** (…) or type `/` at the start of a paragraph and search
for a command. Select text for a floating toolbar. **Typography** changes
the font and spacing. Other commands convert case, insert symbols or emoji,
set text and highlight colors by HEX or RGB, or toggle the browser spell
checker. Ctrl or Command + Shift + F opens case-sensitive find and replace.
Press Escape to exit distraction-free mode.

Use **Insert block** (+) for columns, callouts, buttons, tabs, accordions,
a table of contents and page breaks. The first paragraph in an accordion
or tab supplies its label. Edit the content in Write and test interactions
in Preview. YouTube, Vimeo, Instagram and X links load the external provider
only when readers choose to load the embed. Provider restrictions and the
site's frame policy may prevent playback. The original link remains available.

**Draft history** saves up to 12 revisions in local browser storage when
`autosave()` is enabled. Set the interval in seconds. Compare a saved revision
with the current article, then choose **Restore** or **Cancel**. Drafts never
replace server content automatically. **Clear history** removes this field's
saved revisions. `templates()` enables starter layouts and saving up to 12
reusable article templates. Both features are off by default.

Drafts and templates stay on the device and are accessible to users sharing
the same browser profile and site. Draft keys include the page path, form,
field and optional key. Supply a unique key for each author and article.
Templates are shared by page path. Avoid local storage for sensitive content.
Clearing browser data removes the saved copies.

**Files** loads a separate conversion bundle on demand.

- Import text, headings, common inline formatting and simple tables from
  DOCX. Embedded files, images and exact Word layout are omitted.
- Paste tab-separated spreadsheet cells or import CSV up to 500 rows and 50
  columns. The first row becomes the header. The import limit is 10 MB per
  file and 5 MB for the uncompressed Word document XML.
- Export a static HTML document or Markdown. Media stays linked. Use
  **Print or save PDF** to open the browser's print dialog.

### Editor presets and standalone mounting

Call `->editorPreset('compact')` for the basic toolbar and a 160 px writing
area. The `article` preset adds templates, reading time, an outline and block
editing. The `document` preset enables a 600 px workspace, outline, device
previews, templates, word count and block editing. Explicit options override
preset defaults. Presets leave storage and sharing up to the application.

A textarea can live outside a form. Load the module once and call
`mountEditor` after adding the field to the page. Adjust asset paths for
a subdirectory installation.

```html
<label for="article">Article</label>
<textarea id="article" name="story"></textarea>
<script type="module">
import {mountEditor} from '/assets/core/js/laika-editor.js';

const field = document.querySelector('#article');
field.addEventListener('laika:editor:configure', ({detail}) => {
    detail.blocks.Disclosure = '<p><strong>Disclosure</strong></p><p>Pending review</p>';
    detail.commands.push({
        label: 'Insert date',
        action: ({insert}) => insert('<p>' + new Date().toISOString().slice(0,10) + '</p>')
    });
});
const instance = mountEditor(field, {preset:'document', height:480});
field.addEventListener('input', () => console.log(field.value.length));
// Before removing this view, call instance.destroy() to restore the textarea.
</script>
```

Repeated mounts return the current instance. Read `instance.editor` for the
Tiptap API and `instance.root` for the surrounding controls. Standalone
forms can pass `csrf` and `imageLibrary` in the options. Apply the same
server-side rich text cleaning and authorization as a FormBuilder field.

### Custom image providers

Supply a trusted async function through the `mediaProvider` option or set
`detail.mediaProvider` during configuration. This example adapts a custom
endpoint to the gallery, pasted images and edited copies.

```js
async function mediaProvider({input, data, signal}) {
    if (data) data.set('_token', input.form?.elements.namedItem('_token')?.value || input.dataset.csrf);
    const response = await fetch('/article-media', {
        method: data ? 'POST' : 'GET', body: data, signal,
        headers: {Accept:'application/json'}
    });
    if (!response.ok) throw Error('Could not update the article library.');
    return response.json();
}
document.addEventListener('laika:editor:configure', ({detail}) => {
    if (detail.input.name === 'story') detail.mediaProvider = mediaProvider;
});
```

Register this listener before mounting. Replace `/article-media` with your
application endpoint. For a standalone textarea, supply the CSRF token as
`mountEditor(field, {csrf: token, mediaProvider})`.

An absent `data` requests a listing. Return `{images, limit, formats, quality}`
with a byte limit and an array of extensions. Each image has `name`, `original`,
`src`, `size`, `title`, `alt`, `caption` and optional `thumbnail`, `folder` and
`usage`. Serve images at same-site paths beginning with a single slash.
For writes, inspect the supplied FormData. Return the saved item for an
`image` upload, a metadata edit by `name`, or an `action` of `replace` or
`move`. A successful `delete` returns `{deleted: name}`. Reject failed
operations. Enforce file validation, ownership and CSRF on the server.

### Document tools

Open **All commands** in the full editor.

- **Equation** previews LaTeX using KaTeX. Put the cursor inside an equation
  and reopen the command to edit it. Code blocks automatically highlight
  common languages up to 20,000 characters. Source text stays editable.
  Ship `laika-render.js` beside the editor and article scripts for rendering.
- **Block library** opens a shelf of layouts and registered blocks. Drag to a
  position or click to insert at the caret.
- **Page layout** wraps a selection or inserts a page. Choose A4 or Letter,
  portrait or landscape, and normal or narrow margins. Print support for
  named pages varies by browser.
- **Export Word (.docx)** generates a Word document locally with headings,
  inline formatting, links, simple tables, lists, images and page breaks.
  The first page layout sets paper and margins throughout. Complex blocks
  flatten to text, formulas retain LaTeX and unavailable images use their
  alternative text.
- Select an image and open **Crop & rotate** to adjust brightness, contrast,
  saturation, monochrome or sepia. **Save a copy** uploads the result and
  preserves the original file.

### Shared editor collaboration

Collaboration is optional. Local browser drafts and ordinary HTML fields
do not use these tables. To share revisions, configure the default SQL
connection, enable the feature and apply the pending migrations.

```bash
php laika engine:enable Collaboration
php laika migrate --pretend
php laika migrate
php laika engine:check
```

Use a POST form with CSRF protection and a stable key for each document and
field. Use an explicit key when records share a URL, such as an edit page
that uses a query parameter. The default key uses the request path, form
name and field name.

```php
$form->richText('story', format: 'html')
    ->collaboration('article:' . $articleId . ':story')
    ->comments()
    ->trackChanges()
    ->revisionHistory()
    ->authorAttribution();
```

The last four options default to true. Passing false hides that part of the
interface. The server still records authors and enforces permissions. For
example, hiding attribution does not anonymize the API response.

Grant the relevant role through your identity provider or declare equivalent
capabilities in your application. Accounts is optional.

| Role | Access |
|---|---|
| `collaboration.reader` | `collaboration.view` reads all comments, submissions and revisions in scope. |
| `collaboration.contributor` | Reader access plus `collaboration.comment` and `collaboration.suggest`. |
| `collaboration.editor` | Contributor access plus `collaboration.save` for saving and restoring, and `collaboration.review` for decisions. |

**Document access** applies across the current tenant by default. A document
key comes from the client. For private records, restrict
`authorization.decision` using the document key passed as its subject.
Resolve tenant membership and enter the verified tenant context before
handling either request. The built-in authenticated GET and POST routes use
`/editor/collaboration`. To mount your own routes behind a membership check,
set `'routes' => false` in `config/Collaboration.php`, route both methods to
`App\Engine\Collaboration\EditorEndpoint` with authentication and CSRF
protection, and pass the local URL as the second argument to `collaboration()`.

The form demo shows **Collaboration** to signed-in users with view access
to `demo:forms:story` when the built-in routes are active. Use sample content.

1. In **Revisions**, save the first shared draft. Saving, accepting and
   restoring create revisions in `editor_entries`. Restoring keeps history.
2. Select text in one paragraph and choose **Discuss selection** in the
   floating toolbar or open **Collaboration → Comments** to post a thread.
   Click a highlighted passage to reply. If the passage changes, the thread
   retains its quote and can be read even when the text cannot be located.
3. In **Changes**, start tracking, edit, review your edits and submit them.
   Each submission is one proposal against a specific revision. Reviewers
   can accept or reject the proposal, or choose **Review individual blocks**.
   Checked blocks use the proposal, unchecked blocks retain the original.
   A table or list counts as one top-level block. Apply decisions once to
   finish the review. Rejecting every changed block preserves the revision.
   A newer shared revision prevents acceptance of an outdated proposal.
4. Reopen the panel or choose **Refresh** for updates from other authors.
   Compare the latest revision before loading it over a local draft.

Reviewers can **Resolve** or **Reopen** a discussion. Resolved threads
stay readable and accept replies after reopening. Mention someone by typing
`@` followed by their full display name. A badge indicates mentions and replies
to threads you started. The editor checks them on refresh and every fifth live
poll. The bubbling `laika:mentions` event carries newly observed comment IDs
in `detail`. Names can match multiple readers. A mention grants no document access.

### WebSocket updates and offline work

First [enable collaboration](#shared-editor-collaboration) and verify that
[two signed-in editors can sync](#optional-live-editing). For quicker
updates, run the optional relay from the project root. Replace
`https://example.org` with your application origin.

```bash
npm --prefix tools/editor ci --ignore-scripts
EDITOR_ORIGIN=https://example.org PORT=8787 node tools/editor/broker.mjs
```

Proxy a WebSocket path to `127.0.0.1:8787`, preserving the Origin header.
Restrict access to signed-in users at the proxy. Use the exact browser
origin including any non-default port. Configure a field with a stable
document key and a draft key scoped to tenant, user and document.

```php
$form->richText('story', 'html')->editorPreset('document')
    ->collaboration("article:$articleId")->liveEditing(3)
    ->editorSocket('wss://example.org/editor-events')
    ->autosave(5, "$tenantId:$userId:$articleId");
```

Clients send a document channel hash once and a refresh hint after writes.
The relay shares only these hints. PHP checks access on every fetch and save.
A channel hash is not an access credential. Polling continues if the socket
drops. Editors can keep typing in an open tab offline. On reconnect, live
editing checks the latest revision and merges disjoint changes. Conflicts
require comparison. Enable browser autosave for recovery after closing the
tab and use **Draft history and comparison** to restore a saved copy.

### Mentions, notifications and review

Type `@` in a comment or reply to see matching document contributors.
Opening Comments records receipts per user and document in `editor_entries`.
To include other authorized participants and deliver inbox or email alerts,
configure the shared Collaboration service when your app boots. Supply a
directory that resolves the current tenant at call time.

```php
use App\Engine\Collaboration\Collaboration;
use App\Engine\Mail\Mailer;
use App\Engine\Notifications\Notifications;

$container->get(Collaboration::class)->participants(
    fn(string $document): iterable => $directory->authorizedEditors($document),
    inbox: $container->get(Notifications::class),
    mailer: $container->get(Mailer::class),
);
```

Here `$container` is the application service container. Implement
`$directory->authorizedEditors($document)` in your application to return
`App\Engine\Auth\Identity` objects for people allowed to read that document.
For inbox delivery, run `php laika engine:enable Notifications` followed by
`php laika migrate`. For email, configure the mail transport and
[queue worker](background-work.md). Include a verified
`email` attribute for mail delivery. Display names can match multiple users.
Omit either named argument to disable that channel. The editor and
framework inbox have independent read status. Alerts contain the author and
document key. No contact addresses are returned to the editor.

Use **Review characters** on a proposal with unchanged markup. Checked
edits use the proposed Unicode characters. Uncheck an edit to keep the
original. The server validates decisions against the saved versions.
Use block review for structural changes, more than 1,000 edits or combined
HTML exceeding 128 KiB.

### Optional live editing

```php
$form->richText('story', 'html')
    ->collaboration('article:' . $articleId . ':story')
    ->liveEditing(seconds: 2);
```

The default workflow is manual. Live mode polls the same endpoint every
1–10 seconds while Write is active. It shares names and cursor positions.
Presence expires after 15 seconds. Only users with save access automatically
write revisions. Save an initial shared revision before inviting collaborators.
Live mode creates a revision for each changed polling interval. Sharing a
revision leaves publishing and model updates to the application.

The editor merges disjoint changes against its last synchronized document.
Ambiguous or overlapping edits pause sync. Open **Collaboration → Revisions**
and compare the latest revision. Choose **Load into editor** to take that
version or **Keep my draft against this revision** to resume with your local
content. Copy any text you want to preserve first. Local changes can save
on the next poll. Tracking and pending proposals pause automatic saving.
There is no guarantee of a final poll before closing the page.

To verify sync, open the same saved revision in two browser sessions
with editor access. Edit one paragraph in the first session. Leave both
tabs visible in **Write** mode and check that the other session receives
the change after a few polling intervals. If it stalls, see
[editor troubleshooting](../troubleshooting.md#rich-text-editor).

The store accepts up to 1 MB of HTML per revision. Set `Collaboration.retain`
to a positive integer to prune old revisions on the next write of a new
revision for each document. Zero keeps all history. Revisions referenced by
proposals remain available for comparison, so the total may exceed the target.
Back up existing history before enabling deletion. Disabling the module
keeps stored data.

### Writing and review

Open **All commands** in the full editor. Choose **Footnote** or **Reference**
to insert a note at the cursor. Double-click the marker to edit it. Preview
collects the notes in reading order with links back to each marker.
**Toggle heading numbering** adds hierarchical numbers to existing headings
and updates them as headings change. Run it again to remove numbering.
Type `==highlight==` or `[label](https://example.com)` to format as you write.

Search for **Review** in the commands list to find these tools.

- **Accessibility checker** links to blank image descriptions, skipped or
  empty headings, generic link labels and tables without column headers.
  Blank alt text can be appropriate for decorative images.
- **Readability** estimates sentence lengths and flags sentences over 25 words.
- **Check links** lists destinations first. Starting the check sends
  credential-free browser requests to those destinations, including external
  sites. It uses HEAD and retries with GET on 400, 405 or 501 responses.
  Only 404 and 410 are marked broken. Check blocked requests manually.
- **SEO preview** shows a search snippet and character counts. Use
  `->seoMetadata('seo_title', 'seo_description')` on an HTML field to register
  two optional hidden strings (255 and 1,000 characters). Supply existing
  values through `fill()` and persist the two values from `validated()` with your
  model. Use distinct field names for each editor. Without this option the
  preview stays local. SEO values stay separate from article HTML and shared revisions.

### Table tools

Click a cell. Use **Rows** or **Columns** to open the reorder dialog, drag
items or use arrow buttons, then apply. **Table → Cell borders** changes just
the selection. **Table → Sticky and mobile layout** keeps the header row in
view or stacks each row with column labels in narrow previews and articles.

**Table → Formula** replaces the selected cell content with SUM, AVG, COUNT,
MIN, MAX, PRODUCT or RANGE (maximum minus minimum).
These recalculate from numeric cells above in that column, ignoring text,
blank cells and other formula results. Use decimal points without currency
symbols or grouping separators. An empty average displays a dash. Removing a
formula keeps the last result. Split merged cells before using formulas,
stacking or reordering. The saved HTML contains the calculated values.

### Publishing

For published articles, wrap the filtered HTML in an element with class
`le-article`, include the editor stylesheet and run the lightweight article
module after adding the markup. This enables interactive blocks and applies
saved column widths without loading the editor.

```js
import { enhanceArticle } from '/assets/core/js/laika-article.js';
document.querySelectorAll('.le-article').forEach(enhanceArticle);
```

Adjust the asset URL if your application runs under a base path.

### Audio, video and documents

Register GET and POST for `App\Engine\Media\EditorAttachments` at the same
local path. Authorize readers on GET and permitted uploaders on POST. Keep
CSRF protection enabled. Name the GET route `editor.attachments` and call
`->attachmentLibrary('editor.attachments')` on the HTML field in a POST form. The demo exposes
the handler only for local requests, under the same rules as the image library.

The handler checks detected MIME type against the extension with PHP fileinfo
and accepts MP3, OGG, WAV, WebM, MP4, PDF, TXT and DOCX up to 10 MB, subject
to PHP and web server limits. It stores files in `system/Storage/editor-attachments/`
and serves documents as downloads. Audio and video use browser playback.
Removing an attachment link from an article does not delete the stored file.

## Editor image library

Open `/forms#editor` under your installation prefix, for example
`http://localhost/lphp/forms#editor` on Apache. Choose **Image** to browse
the library or **Upload files** to select or drop multiple images. The demo
requires a loopback client and a local host name (`localhost`, `127.0.0.1`,
`[::1]`, `*.localhost` or `*.test`). This works with Apache, PHP-FPM and
PHP's built-in server.

Search by filename, title, alt text or caption. Select a thumbnail, edit
its details, then insert the image. Click an image in **Write** to select
left, center or right placement and original, 25%, 50%, 75% or full width.
Choose **Text on left** or **Text on right** to wrap the following content
beside the image. Select **Write beside image** to start typing there.
The image retains its aspect ratio. **Full width** and **Original** return
text below the image. Narrow editors stack the image and text automatically.
**Remove image** in the editor toolbar removes the selected image and caption from the article
and keeps the library file. Use **Undo** to restore the placement.

**Remove image** in the media library asks for confirmation, then
permanently deletes the file from `public/uploads/images/` and its metadata.
It also removes matching images from the active editor. Other saved articles
are unchanged and may contain broken links. Undo cannot restore a deleted file.
Site paths outside the library can only be removed from the article.

Drag the corner handle to resize proportionally. **Appearance** adds frames
and image links. **Crop & rotate** saves edits as a new image and keeps the
original. Enter watermark text and choose opacity here to mark that copy.
Pasting a clipboard image uploads it immediately when a library is configured.
Use **Image gallery** or **Image slider** to select multiple images.
Drag items in the selection list or use the arrows to reorder. Select an
image inside an existing gallery and run the same command to edit the set.
**Before and after** requires two images. Move the divider in Preview to
compare them. Unlinked images outside comparisons open a zoomable lightbox.

In **Media library → Organize**, select images individually or use
**Select all** on the filtered results. Enter a new or existing folder name
and choose **Move**. A blank destination returns images to **Unfiled**.
Folders are metadata, so file URLs stay stable. Moves are saved individually.

Choose **Delete selected** in Organize and confirm the list in the dialog.
The library deletes each selected file individually. A failed request stops the
batch and leaves earlier deletions in effect. **Replace image** changes an
existing library PNG or WebP in place, retaining its URL, format and metadata.
All articles referencing the URL see the replacement after cache expiry.
Invalidate any CDN copies when replacing a file.

New uploads include a thumbnail up to 320 px in the `thumbnails/` subdirectory.
Existing files fall back to their full image. To count usage, inject
`App\Engine\Media\ImageUsage` and call `$usage->sync($documentKey, $html)`
after saving an article, and `$usage->sync($documentKey, '')` on deletion.
Use a stable unique key including any tenant and field. Index existing
articles once. Counts include only registered documents, even when a
document references a file several times. Persist `system/Storage/editor-usage/`
alongside the metadata.

Optional application settings under `media` apply on the server.

| Setting | Default | Purpose |
| --- | --- | --- |
| `editor_formats` | `['png', 'jpg', 'jpeg', 'webp']` | Allowed input extensions, checked against the decoded image |
| `editor_bytes` | 2097152 | Maximum upload bytes, capped at 12 MiB |
| `editor_edge` | 2560 | Longest output edge, up to 4096 pixels |
| `editor_quality` | 85 | Initial WebP quality, 1–100 |
| `editor_disk` | unset | Dedicated public image disk from `storage.disks` |

For S3-compatible storage, configure a dedicated disk with a same-site URL
prefix such as `/media/images`. Map that prefix to the bucket or CDN through
your web server. Keep metadata and usage storage shared between application
instances. Changing disks does not migrate files. Preserve existing URL paths
when moving a library. Avoid sharing a disk with unrelated files.

Choose **Edit image** to change its details or replace it. Editing the
details of a library image updates the library defaults and the current
article. Other articles retain the HTML they already saved. **Site path**
lets you insert a local image without changing library defaults.

Uploads are public immediately, even if you cancel the dialog or discard the
article. The file extension must match the detected format. PHP GD decodes
JPEG, PNG and WebP files up to 2 MB and 12 megapixels. **Optimize as WebP**
is enabled by default in the library, with adjustable quality from 1 to 100
(default 85). The server writes WebP when requested
and supported by GD, otherwise PNG, up to 2560 pixels on the longest edge.
The first upload creates
`public/uploads/images/`. The filename uses ASCII letters, digits and hyphens
from the original name, a random suffix and the output format extension. Names with
no ASCII letters or digits use `image` as the base. Git ignores `public/uploads/`.
The library stores searchable metadata in
`system/Storage/editor-images/`. Keep both directories writable and persistent
across deployments. No database migration is needed.

In your own application, register both routes inside a group restricted to
users allowed to upload, edit and permanently delete public images. Keep CSRF
protection enabled for POST. The library sends `action=delete` and the stored
filename in `name` when deleting a file.

```php
use App\Engine\Media\EditorImages;

$routes->get('/editor/images', EditorImages::class)->name('editor.images');
$routes->post('/editor/images', EditorImages::class);
```

Pass the route to a POST form field so the editor can use the form's CSRF token.

```php
$form->richText('story', format: 'html', imageLibrary: 'editor.images');
```

Without `imageLibrary` or a custom provider, the image dialog accepts a local path, title, alt
text and caption. It makes no library requests.

## Date and time pickers

Use the existing methods to render a date, time or local date and time.

```php
$form->date('day')->label('Event date')->required()
    ->time('start')->label('Start time')
    ->dateTime('reminder')->label('Remind me at')
    ->fill(['start' => '10:30']);
```

Open `/forms#schedule` to try the controls. Enable **Set a reminder** to
show the combined picker. Use the month and year dropdowns or the navigation
arrows. By default the year menu shows 100 years before and 100 years after
the displayed year. Set either offset per field, including zero.

```php
$form->date('birthday')->yearRange(backward: 120, forward: 0)
    ->dateTime('reminder')->yearRange(backward: 5, forward: 10);
```

The menu recenters when you change the year and stays within years 1–9999.
These settings control the dropdown only. Use schema checks for date limits.

Select a day to commit a date. In time and combined pickers, use
**Done** to apply the selection. **Today** and **Now** use the browser's
local clock and apply immediately. **Clear** empties the input.

Press Alt + Down to open from the input. In the calendar, arrow keys move
by day or week, Page Up and Page Down move by month, and Enter or Space
selects a day. Escape closes the panel without applying pending changes.

The panel opens below the input, or above it when it only fits there. On
narrow screens it always opens below and pushes the page down.

The time selector follows the browser's 12-hour or 24-hour preference.
Submitted values remain `YYYY-MM-DD`, `HH:mm` and `YYYY-MM-DDTHH:mm` with
no timezone conversion. The native inputs still work without JavaScript.
Deploy `laika-temporal.js` alongside `laika-ui.js` and `laika-color.js`.

## Color controls

Open `/forms#schedule` and select the calendar swatch. The checkerboard
shows transparency. Expand **More color formats** to try the other controls.

```php
$form->color('accent')->label('Calendar color')
    ->alpha()->format('hex')
    ->palette(['#157568', '#D97706', '#6366F1'])
    ->fill(['accent' => '#157568CC']);
```

The named input submits one string. The last two HEX digits represent opacity.
`00` is transparent, `CC` is 80% opaque and `FF` is fully opaque. A six-digit
HEX prefill on an alpha field opens at full opacity. Allow nine characters
when storing HEX with alpha.

| Declaration after `color('accent')` | Example value |
|---|---|
| Default or `format('hex')` | `#157568` |
| `alpha()` or `format('hexa')` | `#157568CC` |
| `format('rgb')` | `rgb(21, 117, 104)` |
| `format('rgba')` | `rgba(21, 117, 104, 0.8)` |
| `format('hsl')` | `hsl(172, 70%, 27%)` |
| `format('hsla')` | `hsla(172, 70%, 27%, 0.8)` |

`alpha()` also works with `rgb` and `hsl`. Use `alpha(false)` to remove
transparency. PHP validates the selected format, RGB integers from 0 to 255,
hue from 0 to 360, percentages from 0 to 100 and alpha from 0 to 1.

The UI module imports `laika-color.js` from the same directory. Keep both
assets together when publishing. Without JavaScript, opaque HEX uses the
native color input and the other formats use editable text fields.

- Open with the swatch or Alt + Down from the text field. Use Tab and the
  arrow keys for saturation, brightness, hue and opacity. Escape closes the panel.
- Palette colors are six-digit HEX and preserve the current opacity. Pass
  `palette([])` to hide presets. Up to eight recent colors are stored in
  local storage per page, form and field when storage is available.
- **Pick** samples the screen where EyeDropper is available in a secure
  context. **Copy** uses the clipboard or selects the value for manual copying.
  **Clear** empties the field. **Reset** restores the initially rendered value.

## Advanced tables

Use a mix of named tones and hex backgrounds in a badge column. The keys
match the displayed text. Laika chooses black or white text for each hex
background. Try the [Advanced columns example](../../modules/Example/Tables/TableGallery.php)
at `/tables/columns`.

```php
$table->column('status')->badge([
    'Active' => '#000adc',
    'Archived' => '#ffffff',
    'Pending' => 'warning',
]);
```

```php
$table = $tables->query($products, $request)->name('inventory')
    ->endpoint('products.index')->column('id')
    ->column('name')->searchable()->editable('products.rename', $canEdit)
    ->column('category_id')
    ->relationship('category', $categories, 'category_id', 'name')
    ->column('created_at')->sortable()
    ->column('price')->sortable()->column('quantity')
    ->computed('value', static fn(array $row) => $row['price'] * $row['quantity'])
    ->columnSearch()->dateRange('created_at')->numberRange('price')
    ->groupBy('category_id')->aggregate('quantity')->aggregate('price', 'avg')
    ->details(static fn(array $row) => 'Product code ' . $row['id'])
    ->action('Delete', 'products.delete',
        allows: $canDelete, confirm: 'Delete this product?')
    ->bulkAction('Archive', 'products.archive', $canArchive, confirm: 'Archive selected products?')
    ->paginate(25)->pageSizes([10, 25, 50])->crossPageSelection(200)
    ->customize($userPreferenceKey)->stickyHeader()->printable()
    ->autoRefresh(60)->export(['csv', 'pdf', 'xlsx']);

return $table->respond();
```

Both `$products` and `$categories` are scoped QueryBuilder instances. The
related query looks up the declared foreign key against `id` by default.
Use the `key` argument for another unique key. Lookups run in batches of
up to 100 rows. Computed callbacks can read earlier columns. Related and
computed columns appear in JSON and downloads. Use database columns for
search, sorting, grouping and aggregates.

- Combine `column[name]=tea`, `from[price]=5`, `to[price]=20`,
  `to[created_at]=2026-12-14` and `size=10` with the usual parameters.
  The ending date includes that whole day. The default page size and
  configured choices are accepted, up to 100.
- Groups use the primary ordering and can continue on another page.
  Footer totals cover the entire filtered query. Choose `sum`, `avg`,
  `min`, `max` or row `count`. Repeat `aggregate()` to combine operations.
  JSON keeps the first operation in `totals` and adds a `metrics` map for
  multiple operations or summary cards.
- Inline edits send the field and CSRF token to the POST, PUT or PATCH
  endpoint. Validate, authorize and persist the update there. Details are
  escaped text. Confirmation prompts require JavaScript.
- Cross-page selection keeps explicit IDs in memory through AJAX navigation.
  Filter changes and full reloads clear it. The default limit is 500 and
  the maximum is 900. Use the same definition and `selected()` on POST.
- `customize()` enables visibility, reordering and width controls. Pass an
  opaque key unique to the current user and workspace to store those layout
  preferences in browser local storage. Hiding columns affects only the
  display. Only declare columns the user may read.
- Auto-refresh uses seconds and pauses while the page is hidden, a control
  has focus or a details panel is open. Both refresh and cross-page selection
  enable AJAX. Print uses the current page and layout.
- Enable PHP's ZIP extension for `xlsx()` or `?export=xlsx`. The workbook
  contains all filtered rows as formatted text in one sheet. XLSX and PDF
  are buffered in memory. Prefer streaming CSV for large reports.

No database migration is required for these controls.

### Paginating millions of rows

For browsing deep into inventory, put the unique key first. Pass a scoped
query with no existing order, offset, grouping or limit. This example uses
a non-null timestamp and `id` to break ties.

```php
$table = $tables->query($products, $request)
    ->name('products')->endpoint('products.index')
    ->column('id')->column('created_at')->column('name')
    ->cursorPagination('created_at', 'desc')
    ->paginate(25)->withoutTotal()->ajax();

return $table->respond();
```

For a query restricted by workspace, consider a composite index on
`(workspace_id, created_at, id)`. Check the database's query plan with
your actual filters. Keep sort values stable while paging. Rows can move if
their sort values change. The cursor fixes the order. For another order,
start a new query without a boundary. SQL sorting controls, row reordering
and grouped display are incompatible with cursor order.

- Send the returned `nextCursor` as `after` or `previousCursor` as `before`.
  URL-encode the token and keep the same filters. Leave both out to start
  over. Treat tokens as public boundary values. Reapply authorization on
  every request. `page` labels the cursor page and does not set the offset.
- A page of 25 fetches at most 26 records to detect a continuation. The extra
  row stays out of the response. `withoutTotal()` skips the count. Other
  aggregates and relationship lookups can still issue additional queries.
  Remove `aggregate(..., 'count')` when using estimates or skipping totals.
- For numbered links, use `->paginate(25)->paginationPreset('full')`.
  See `/tables/sorting`. If you only need Previous and Next,
  `->simplePagination()->paginate(25)` skips the count but still uses
  offsets. Deep offsets can be expensive.
- `->cacheTotal($cache, $scope, 60)` shares the total across pages of
  the same filtered query. Use a shared cache store, rotate the scope
  on changes and allow for temporarily stale page numbers. Alternatively,
  `->estimatedTotal($estimate)` displays a value supplied by your application
  with an approximation sign. It cannot determine the last page. Use a
  scoped estimate for the filtered population.
- `->paginate(50)->virtualScroll(3)->withoutTotal()` retains three pages.
  Scroll back to reload discarded pages. Use fixed-height rows and a page
  size large enough to fill the viewport. Try `/tables/large`.
  Plain `infiniteScroll()` keeps previously loaded rows.

For development, create `$stats = new \App\Engine\Presentation\PaginationDiagnostics($connection, 100)`,
call `$table->diagnosePagination($stats)->data()` and inspect `$stats->entries()`.
Timings are in milliseconds. `slow_page` and `slow_count` use your threshold.
`deep_offset` appears at 10,000 skipped rows. `check_order_index` means
the index metadata did not show an obvious match for the ordering columns
after equality filters. This is a heuristic for single tables and adds a
metadata query. `index_metadata_unavailable` indicates that lookup failed.
Check the query plan before adding indexes. Full page cache hits skip the
database and produce no timing entries.

Run `php tools/benchmark-pagination.php` to compare the same 25 rows after
900,000 records in an isolated million-row SQLite database. The script
reports the median of seven runs after warmup. The cursor benchmark assumes
the boundary is already known. Use representative production-like filters,
indexes and hardware for capacity planning.

### Filter and edit inventory

Start with a query scoped to the user's workspace. Use the unique key as
the first column and declare only fields the user may see. All declared
database columns become available to advanced filters.

```php
$table = $tables->query($products, $request)->name('inventory')
    ->endpoint('products.index')->preset('modern')->resizable()->stickyHeader()
    ->column('id')->freeze('id')->rowNumbers()
    ->column('name')->searchable()->sortable()
    ->column('stock')->sortable()->progress(100)
    ->editable('products.stock', $canEdit, ['id' => '{id}'])->inputType('number')
    ->column('revision')->versioned('revision')
    ->column('category')->multiFilter('category', ['Inventory' => ['Tea', 'Coffee']])
    ->column('created_at')->date('d M Y')->dateRange('created_at')
    ->multiSort()->filterPreset('Low stock', [['and','stock','lt','20','']])
    ->aggregate('stock')->aggregate('stock', 'avg')->summary()
    ->chart('category', 'stock')->paginate(25)
    ->export(['csv', 'xlsx', 'pdf'])->selectableExports();

return $table->respond();
```

For a full page, embed `$table->render()` and return `$table->respond()`
for AJAX, JSON and downloads. Load the standard UI stylesheet and JS module.
Arrow keys move between cells. Enter activates the first control. Escape
leaves fullscreen. Header grips resize columns and the Columns panel provides
a keyboard alternative. The Share control copies the current query, so keep
private information out of filter values.

For edits, validate the submitted fields, authorize the change and use
`Table::checkVersion($request, $row['revision'])`. Also include the version in
the update itself to handle changes between reading and writing. Return HTTP
409 if the conditional update affects zero rows. Increment the revision in
the same statement. The controller owns create, duplicate, soft delete,
restore, undo and position changes. Use transactions for multi-row changes.

### Saved table views

`savedViews($opaqueKey)` saves named searches and layouts in browser
storage. Scope the key to the signed-in user and workspace. For database
storage, create an application migration with `TableViews::install($tables)`
in `up` and `$tables->drop('table_views')` in `down`. Only run the rollback
if losing saved views is acceptable. Register an authenticated CSRF-protected
POST route named `inventory.views` and call
`->savedViews($opaqueKey, 'inventory.views')`. The route handler can return

```php
return (new TableViews($connection))->respond(
    $request, (string) $workspaceId, (string) $userId, 'inventory'
);
```

Derive both IDs on the server. Each scope has one list of up to 30 views
and 32,000 bytes of JSON. A save replaces that list. Keep column visibility
separate from access control. Test database migrations on your target driver.

### Queue bulk work and reports

Copy [RunTable](../../modules/Example/Jobs/RunTable.php) into the module that owns the work and update its namespace. It is a normal application queue job wrapping the engine’s `TableWork`. Import your module’s `RunTable` in the examples below.

For modest selections, call `selected('Archive')` on POST using the same
scoped table and permissions as the GET. For all matching rows the form
submits `all_matching=1` and retains filters on the URL. For larger tasks,
create a class implementing `TableTask`. Its `table(array $context): Table`
must recheck permissions and rebuild the scoped query from trusted job data.
Use `TableBulkTask` for mutations and implement `apply()` for batches of up
to 100 rows. See [the working example](../../tests/Feature/TableGalleryTest.php).
Jobs process matches at execution time. Earlier batches can complete before
an error. Make writes idempotent so retries are safe.

```php
$job = new TableWork(InventoryTask::class, ['user' => $userId], action: 'Archive');
$queue->push(new RunTable($job));
$progressId = $job->id;
```

Keep the ID with the authenticated owner. An authorized progress handler can
read `TableWork::progress($cache, $progressId)`. Configure a shared cache,
a persistent queue and its worker for processing across requests. The
synchronous queue runs immediately. For scheduled mail, register a callback
in your module and use an application-owned report definition and recipient.

```php
$module->schedules(static function (ScheduleCollector $schedule): void {
    $schedule->call('inventory.daily', static function (Queue $queue): void {
        $queue->push(new RunTable(new TableWork(
            DailyInventory::class, ['workspace' => 7], format: 'pdf',
            disk: 'reports', recipient: 'inventory@example.com'
        )));
    })->dailyAt('08:00');
});
```

Import `App\Engine\Scheduler\ScheduleCollector`, `App\Engine\Queue\Queue`
and `App\Engine\Presentation\TableWork`. Configure the scheduler, disk, mail
transport and worker. Restrict report downloads to authorized users. Clean
up old reports according to your retention policy. Attachment delivery reads
the file into memory, so use a private download for large exports.
