# Forms, tables and editor API

Start with the [working examples](../guides/forms-and-tables.md). Use this
reference to look up PHP parameter names, types, defaults and return values.
The classes are [experimental](../../STABILITY.md). Each section links
to the source, including imports for the short type names.

| Task | Entry points |
|---|---|
| Create and submit forms | [FormBuilder](#formbuilder), [Form](#form), [shared controls](#component) |
| Configure rich text | [Editor options](#editor-options), [browser API](#browser-api), [HTML filtering](#richtext) |
| Upload files or images | [EditorImages](#editorimages), [EditorAttachments](#editorattachments), [ImageUsage](#imageusage), [MediaManager](#mediamanager) |
| Share a document | [Collaboration](#collaboration), [request fields](#collaboration-requests), [review](#blockreview) |
| Query and export tables | [DataTable](#datatable), [Table](#table), [Spreadsheet](#spreadsheet) |
| Build PDF reports | [Pdf](#pdf), [PdfDocument](#pdfdocument) |
| Inspect support types | [Field helpers](#formfield), [route and row helpers](#namedtarget) |

## Reading the signatures

- A parameter without a default is required. A leading `?` permits `null`.
  Use the parameter names without `$` for PHP named arguments.
- Inject factories and services through the application container. Constructor
  signatures are included for manual wiring and tests.
- Form and table configuration calls return the same builder. A field or
  column modifier applies to the most recently added field or column.
  PDF configuration returns a new document. Keep its return value.
- A route parameter map uses string keys and string, integer or float values.
  Pass a registered route name with that map, or a local path with no map.
  See [named routes](../guides/forms-and-tables.md#named-routes).
- Methods listed under Component are available on both Form and Table.
  Internal helpers explain how the builders work. Prefer the builders in
  application code.

## Forms and controls

These classes use the `App\Engine\Presentation` namespace.

```php
use App\Engine\Presentation\FormBuilder;

function articleForm(FormBuilder $forms, int $articleId): string
{
    // Register articles.update with an id route parameter.
    return $forms->create('article')
        ->action('articles.update', ['id' => $articleId])
        ->text('title')->required()->length(1, 150)
        ->richText('story', format: 'html')->editorPreset('article')
        ->height(420)->required()
        ->submit('Save article')
        ->render();
}
```

Build the same fields in the write handler. Call `$form->bind()->validated()`
to obtain the filtered values before saving. To display field errors, use
`$form->bind()->render()` on a matching request.

### FormBuilder

[`App\Engine\Presentation\FormBuilder`](../../engine/Presentation/FormBuilder.php) · Inject this factory to start an independent form for each component.

- `__construct(Csrf $csrf, ?Request $request = null, ?TemplateManager $templates = null, ?Router $router = null)` — Supply CSRF protection. The optional request supplies input, templates render custom views and the router resolves named actions.

- `create(string $name, ?Request $request = null): Form` — Use a distinct form name. An explicit request overrides the injected one.

- `fromSchema(Schema $schema, ?Request $request = null): Form` — Copy the schema name and fields into a new form, optionally overriding the request.

- `render(Schema $schema, Request $request, string $action, array $values = [], bool $validate = false, array $parameters = []): string` — Create a schema form for this request and action. Prefill by field name, optionally display validation errors and pass route parameters for a named action.

### Component

[`App\Engine\Presentation\Component`](../../engine/Presentation/Component.php) · Shared fluent options. The return type `static` preserves the concrete builder.

- `ajax(bool $enabled = true): static` — Turn asynchronous UI requests on or off.

- `template(string $name): static` — Use a named component template.

- `icons(IconFactory $icons): static` — Supply the icon factory for named icons.

- `translate(?Closure $translator = null): static` — Pass `fn(string $text): string` or omit it to use the template manager translator.

- `theme(string $name): static` — Choose `native`, `bootstrap` or `tailwind`.

- `classes(array $styles): static` — Map component part names to CSS class strings.

### Form

[`App\Engine\Presentation\Form`](../../engine/Presentation/Form.php) · Use a unique name per field. Add a control before configuring its label, validation or appearance.

- `__construct(string $name, ?Request $request, Csrf $csrf, ?TemplateManager $templates, ?Router $router = null)` — Supply the form name, current request or null, CSRF service, template manager or null and optional router.

- `action(string $path, array $parameters = []): Form` — Set the local submission target. A named route also sets its HTTP method.

- `method(string $method): Form` — Choose GET, POST, PUT, PATCH or DELETE. The initial method is POST. Use a write method for files.

- `grid(int $columns): Form` — Set the layout width to 1–12 columns.

- `field(Field $field, ?string $type = null): Form` — Add a scalar schema field. Omit the control type for automatic selection or pass a compatible type.

#### Field types

- `text(string $name): Form` — Add a single-line text field.

- `email(string $name): Form` — Add an email address field.

- `password(string $name): Form` — Add a masked password input. With the UI assets loaded, the eye button toggles visibility. Resetting or submitting the form hides the password again.

- `hidden(string $name): Form` — Add a hidden value. Validate it on submission.

- `number(string $name): Form` — Add a numeric input that allows fractions.

- `integer(string $name): Form` — Add a whole-number input.

- `textarea(string $name): Form` — Add a multiline plain-text input.

- `date(string $name): Form` — Add a calendar date.

- `time(string $name): Form` — Add a time of day.

- `dateTime(string $name): Form` — Add a local date and time.

- `yearRange(int $backward = 100, int $forward = 100): Form` — Set year offsets before and after the current year for a date or date-time field. Each accepts 0–9,998.

- `color(string $name): Form` — Add a color picker.

- `alpha(bool $enabled = true): Form` — Include or remove the alpha channel of the current color format.

- `format(string $format): Form` — Choose hex, hexa, rgb, rgba, hsl or hsla for a color field.

- `palette(array $colors): Form` — Pass a list of six-digit hex colors such as `['#157568', '#FFFFFF']`.

- `file(string $name): Form` — Add a file input and enable multipart submission.

- `checkbox(string $name): Form` — Add a checkbox. An absent active checkbox binds as false.

- `toggle(string $name): Form` — Display a boolean control as a switch.

- `select(string $name): Form` — Add a dropdown, then supply options, dependent choices or a remote source.

- `radio(string $name): Form` — Add a single-choice radio group and supply options.

#### Editor options

- `richText(string $name, string $format = 'markdown', ?string $imageLibrary = null): Form` — Add a Markdown or HTML field. Choose `html` for the visual editor. The optional image library accepts a route name or site path.

- `editorPreset(string $preset): Form` — Choose `compact`, `article` or `document`. Explicit options override the preset.

- `toolbar(array|string $preset): Form` — Choose `basic`, `full` or an ordered list of distinct [control names](../guides/forms-and-tables.md#editor-commands-and-drafts). Use a vertical bar between groups.

- `editorLocale(string $locale, array $labels = []): Form` — Set a locale such as `bn-BD`. Map English labels to nonempty translated strings for overrides.

- `editorTheme(string $name): Form` — Set a CSS theme identifier starting with a letter, followed by letters, digits, underscores or hyphens. Maximum 64 characters.

- `height(int $pixels): Form` — Set the editor height in pixels, from 100 to 2,000.

- `imageLibrary(string $path, array $parameters = []): Form` — Connect the gallery to GET and POST at the same destination. Supply route parameters for a named destination.

- `attachmentLibrary(string $path, array $parameters = []): Form` — Connect the media and document endpoint. Pass route parameters when required.

- `autosave(int $seconds = 30, string $key = ''): Form` — Keep browser drafts every 1–86,400 seconds. Scope the key to the user, tenant and record. Omit this method to leave autosave off.

- `wordCount(bool $show = true): Form` — Show or hide the word and character counts. Word count starts enabled.

- `readingTime(bool $show = true): Form` — Estimate reading time using 200 words per minute.

- `templates(bool $enable = true): Form` — Enable the template commands, including reusable browser templates.

- `blockEditing(bool $enable = true): Form` — Enable controls for moving, copying and removing content blocks.

- `outline(bool $enable = true): Form` — Show the heading navigation control.

- `devicePreview(bool $enable = true): Form` — Offer viewport sizes in Preview.

- `contextMenu(bool $enable = true): Form` — Enable the editor context menu.

- `seoMetadata(string $title = 'seo_title', string $description = 'seo_description'): Form` — Bind the SEO preview to the two named form fields. Declare those fields separately.

- `collaboration(?string $document = null, ?string $endpoint = null): Form` — Use a stable document key of 1–255 characters. Omit it to derive the key from path, form and field. The endpoint defaults to the built-in collaboration route.

- `liveEditing(int $seconds = 2): Form` — Call after `collaboration()`. Set a polling interval of 1–10 seconds. Omit for manual collaboration.

- `editorSocket(string $url): Form` — Call after `liveEditing()` with a complete `ws://` or `wss://` relay URL. Polling continues as a fallback.

- `comments(bool $enable = true): Form` — Toggle the discussion interface. Enabled with collaboration by default.

- `trackChanges(bool $enable = true): Form` — Toggle the proposal and review interface. Enabled with collaboration by default.

- `revisionHistory(bool $enable = true): Form` — Toggle revision history. Disabling it leaves the shared draft accessible.

- `authorAttribution(bool $enable = true): Form` — Toggle author labels. The service still records authors.

Use these options immediately after an HTML field. An incompatible field raises `LogicException`. Invalid options such as an out-of-range height raise `InvalidArgumentException`. See [editor examples](../guides/forms-and-tables.md#visual-rich-text-editor).

#### Layout and field behavior

- `fieldset(string $label): Form` — Begin a group with the supplied legend.

- `step(string $label): Form` — Start a wizard step with this label.

- `tab(string $label): Form` — Start a tab with this label.

- `accordion(string $label): Form` — Start a collapsible group with this label.

- `label(string $label): Form` — Set the field caption.

- `css(string $classes): Form` — Add CSS classes to the current control.

- `placeholder(string $value): Form` — Set the empty-field hint.

- `fieldTemplate(string $name): Form` — Render the field with a named template.

- `fieldIcon(string $name): Form` — Set the field icon by name.

- `rows(int $rows): Form` — Set textarea rows, with a minimum of one.

- `span(int $columns): Form` — Set how many grid columns the control occupies, with a minimum of one.

- `readonly(): Form` — Preserve the prefilled value during binding.

- `disabled(): Form` — Exclude this field from active input.

- `required(): Form` — Require a value for the active field.

- `min(int|float $value): Form` — Set a minimum numeric value.

- `max(int|float $value): Form` — Set a maximum numeric value.

- `length(?int $min, ?int $max): Form` — Set string length bounds. Pass null for an open end, for example `length(null, 160)`.

- `checked(bool $checked = true): Form` — Set the initial checkbox state.

- `options(array $options): Form` — Pass a value-to-label map. Selects also support [groups and disabled options](../guides/forms-and-tables.md#grouped-select-options).

- `searchable(): Form` — Add search to a dropdown.

- `multiple(int $limit = 20): Form` — Allow 2–100 values on a select or file field.

- `repeatable(int $limit = 10): Form` — Allow 2–100 entries for a supported scalar input. HTML editors need separate names.

- `visibleWhen(string $field, string|int $value): Form` — Show the control when a previously declared scalar field equals the expected value.

- `dependsOn(string $field, array $choices): Form` — Map values of a previously declared parent field to local select options.

- `remote(string $url, Closure $allowed, ?string $parent = null, array $parameters = []): Form` — Search a named route or local endpoint. The callback `fn(string $value, string $parentValue): bool` validates a submitted choice. Optionally specify the parent field and route parameters.

- `accept(string $types): Form` — Set accepted upload types, for example `image/png,image/jpeg`.

- `maxBytes(int $bytes): Form` — Limit the size of each uploaded file in bytes.

- `preview(): Form` — Enable a file preview.

- `dropzone(): Form` — Enable drag-and-drop file selection.

- `submit(string $label, ?string $icon = null): Form` — Set the submit caption and optional icon name.

#### Input and results

- `fill(array $values): Form` — Prefill by field name before binding.

- `model(Model $model): Form` — Prefill from the model attributes.

- `bind(): Form` — Read a matching request and clean HTML fields. A method mismatch raises `LogicException`.

- `schema(): Schema` — Build a schema for active controls. Use binding for HTML filtering.

- `validate(): ValidationResult` — Return validation results for the current values, including active uploads.

- `validated(): array` — Bind if needed. Return shaped values or throw `SchemaException` on invalid input.

- `uploads(string $name): array` — Validate the form and return the list of uploaded files for a declared file field.

- `upload(string $name): ?UploadedFile` — Return the first validated upload or null.

- `attach(string $name, MediaManager $media, Model $owner, ?int $thumbnail = null): ?string` — Attach the first upload to a saved model through the media service. The optional thumbnail sets the longest edge in pixels. Return an ID or null.

- `render(bool $validate = false): string` — Return the form HTML. A bound form shows validation errors automatically. Pass true to validate prefilled values.

### RichText

[`App\Engine\Presentation\RichText`](../../engine/Presentation/RichText.php) · Call `RichText::clean($submittedHtml)` when processing an editor outside FormBuilder.

- `static clean(string $html): string` — Rebuild supported markup from UTF-8 HTML. Returns an empty string for empty or unusable input. Use the result in an HTML body.

### EditorLabels

[`App\Engine\Presentation\EditorLabels`](../../engine/Presentation/EditorLabels.php) · `EditorLabels::BENGALI` maps English interface labels to Bengali text. Use `editorLocale("bn-BD")` to apply it. This class declares no public methods.

### FormField

[`App\Engine\Presentation\FormField`](../../engine/Presentation/FormField.php) · Field state used by Form. `FormField::DEFAULT_YEAR_RANGE` is 100 in each direction.

- `__construct(Field $field, string $type)` — Store the schema field and its control type.

- `parentValue(array $values): string` — Look up the current parent selection in a field-to-value map.

- `choices(array $values): SelectOptions` — Return the applicable options for the current parent selection.

- `definition(array $values = []): Field` — Build the schema field using current values, choice rules and validation settings.

- `uploadError(?UploadedFile $file): ?string` — Return an error message for a failed or missing required upload, or null on success.

### SelectOptions

[`App\Engine\Presentation\SelectOptions`](../../engine/Presentation/SelectOptions.php) · Internal option normalizer. Use `Form::options()` on a select.

- `__construct(array $options = [])` — Normalize a value-to-label map with optional groups and disabled items.

- `translated(Closure $translate): array` — Return the rendered option structure using a string-to-string label translator.

### ColorFormat

[`App\Engine\Presentation\ColorFormat`](../../engine/Presentation/ColorFormat.php) · String-backed enum with Hex, Hexa, Rgb, Rgba, Hsl and Hsla cases. Use lowercase values with `Form::format()`.

- `hasAlpha(): bool` — Check whether the format includes opacity.

- `withAlpha(bool $alpha): ColorFormat` — Return the corresponding format with or without opacity.

- `example(): string` — Return a sample string in this format.

- `pattern(): string` — Return the validation pattern for this format.

## Data tables and reports

Use `App\Engine\Presentation` classes with a query already restricted to
records the current user may access. For example, with injected `DataTable`
and a product `QueryBuilder`, return the following response.

```php
return $tables->query($products)
    ->name('products')->column('id')
    ->column('name', 'Product')->searchable()->sortable()
    ->column('price')->currency('BDT')->sortable()
    ->action('Edit', 'products.edit', parameters: ['id' => '{id}'])
    ->paginate(25)->export(['csv', 'xlsx', 'pdf'])
    ->respond();
```

Register the named route and include `id` in the query results.
See [table requests and outputs](../guides/forms-and-tables.md#query-parameters-and-outputs).

### DataTable

[`App\Engine\Presentation\DataTable`](../../engine/Presentation/DataTable.php) · Inject this service to build a table or fetch a page of rows.

- `__construct(?Request $request = null, ?Csrf $csrf = null, ?TemplateManager $templates = null, ?Router $router = null)` — Optionally supply the active request, CSRF service for write actions, template manager and router.

- `query(QueryBuilder $query, ?Request $request = null): Table` — Start a table from a database query. The explicit request overrides the injected request.

- `page(QueryBuilder $query, array $columns, array $searchable = [], string $search = '', array $filters = [], ?string $sort = null, string $direction = 'asc', int $page = 1, int $perPage = 25): array` — Supply allowed column names, searchable names, search text, equality filters keyed by column, sort name and direction (`asc` or `desc`). Sort defaults to the first column. Page starts at 1, up to 10,000,000. Page size is 1–100. Returns `total`, `page`, `perPage` and `rows`.

- `static filtered(QueryBuilder $query, array $searchable, string $search, array $filters): QueryBuilder` — Internal helper. Apply equality filters and search across the listed columns.

- `static ordered(QueryBuilder $query, array $columns, string $sort, string $direction): QueryBuilder` — Internal helper. Order by the requested column and direction using the declared columns.

### Table

[`App\Engine\Presentation\Table`](../../engine/Presentation/Table.php) · Declare columns before configuring them. Use database columns for filters and aggregates.

- `__construct(QueryBuilder $source, ?Request $request, ?Csrf $csrf, ?TemplateManager $templates, ?Router $router = null)` — Supply the source query, request, CSRF service, template manager and optional router. Prefer `DataTable::query()`.

- `name(string $name): Table` — Set the table identifier. Use a distinct name for each table on the page.

- `title(string $title): Table` — Set the table heading.

- `endpoint(string $path, array $parameters = []): Table` — Set the request destination by local path or route name with a parameter map.

- `column(string $name, ?string $label = null): Table` — Add a unique query column and optional display label.

- `computed(string $name, Closure $compute, ?string $label = null): Table` — Add a derived column using `fn(array $row): mixed` and an optional label.

- `relationship(string $name, QueryBuilder $query, string $foreignKey, string $value, string $key = 'id', ?string $label = null): Table` — Add a display column. Match the source row’s foreign key to the related query’s key and read its value column. Optionally override the label.

- `sortable(): Table` — Enable sorting on the current column.

- `searchable(): Table` — Include this column in searches.

- `badge(array $colors = []): Table` — Map displayed values to `success`, `muted`, `warning`, `danger`, `info` or hex backgrounds (`#RGB` or `#RRGGBB`). Hex backgrounds automatically use black or white text for contrast.

- `css(string $classes): Table` — Set CSS classes for the current column.

- `format(Closure $formatter): Table` — Format a cell with `fn(mixed $value, array $row): string`.

- `currency(string $currency, int $decimals = 2): Table` — Prefix a numeric value with a currency label and show 0–8 decimal places.

#### Filters and display

- `filter(string $column, array $options): Table` — Map filter values to dropdown labels for a column.

- `dateRange(string $column): Table` — Add a date interval filter to the named column.

- `numberRange(string $column): Table` — Add numeric bounds for the named column.

- `columnSearch(): Table` — Enable individual column search controls.

- `pageSizes(array $sizes): Table` — Offer a nonempty list of page sizes, each from 1 to 100.

- `paginate(int $size): Table` — Set the default number of rows per page, from 1 to 100.

- `aggregate(string $column, string $operation = 'sum'): Table` — Compute sum, avg, min, max or count for the filtered results.

- `groupBy(string $column): Table` — Group displayed rows by a column.

- `details(Closure $display): Table` — Render expandable details using `fn(array $row): string`.

- `customize(?string $preferenceKey = null): Table` — Allow users to customize columns. Use a distinct preference key for persistent settings.

- `stickyHeader(): Table` — Keep column headings visible while scrolling.

- `printable(): Table` — Add the print control.

- `autoRefresh(int $seconds = 60): Table` — Refresh the table every 1–86,400 seconds.

#### Actions and output

- `editable(string $url, ?Closure $allows = null, array $parameters = []): Table` — Set an inline edit destination using POST, PUT or PATCH. Optionally allow rows through `fn(array $row): bool` and pass route parameters.

- `action(string $label, string $url, ?string $method = null, ?Closure $allows = null, ?string $icon = null, ?string $confirm = null, array $parameters = [], ?string $group = null): Table` — Add a labeled row action with an optional group heading. Named routes supply the method. Pass an optional row permission callback, icon, confirmation message and route parameters. Use `{column}` for a row value.

- `bulkAction(string $label, string $url, ?Closure $allows = null, ?string $icon = null, ?string $confirm = null, array $parameters = []): Table` — Register a uniquely labeled POST action for selected rows. Supply optional row permission checks, icon, confirmation and route parameters.

- `crossPageSelection(int $limit = 500): Table` — Keep selections across pages with a maximum of 1–900 IDs.

- `selected(string $action): array` — Supply the bulk action label. Validate the posted `ids` list and permissions and return the selected rows.

- `export(array $formats): Table` — Enable a list containing any of `csv`, `xlsx` and `pdf` for `respond()`.

- `data(): array` — Return `total`, `page`, `perPage`, `rows` and optional `totals`.

- `json(): JsonResponse` — Return the current page data as JSON.

- `exportRows(): Generator` — Yield translated headings followed by formatted rows from all filtered pages.

- `csv(): StreamResponse` — Stream a CSV download.

- `xlsx(): Response` — Return an Excel workbook download. Requires PHP ZIP.

- `pdf(): Response` — Return a PDF download.

- `respond(): Response` — Return an enabled export, JSON for `Accept: application/json`, or the rendered HTML response.

- `render(): string` — Return table markup as a string.

### Spreadsheet

[`App\Engine\Presentation\Spreadsheet`](../../engine/Presentation/Spreadsheet.php) · Internal XLSX writer. Use `Spreadsheet::encode([["Product", "Price"], ["Tea", "120"]])` for a standalone workbook.

- `static encode(iterable $rows): string` — Supply rows of cells in display order and receive XLSX bytes. Requires PHP ZIP. Oversized sheets or cells raise `LengthException`.

### Pdf

[`App\Engine\Presentation\Pdf`](../../engine/Presentation/Pdf.php) · Create a separate PDF document for each report. Pass trusted HTML and escape user data.

- `__construct(?TemplateManager $templates = null, ?Storage $storage = null)` — Supply a template manager for template rendering and storage for disk operations.

- `template(string $name, array $data = []): PdfDocument` — Render a named template with a map of template variables.

- `html(string $html): PdfDocument` — Start a document with trusted HTML.

- `table(string $title, iterable $rows): PdfDocument` — Build a titled table from rows of scalar or null cells.

- `report(string $title, iterable $rows, string $filename = 'report.pdf'): Response` — Return a downloadable table report using the specified PDF filename.

### PdfDocument

[`App\Engine\Presentation\PdfDocument`](../../engine/Presentation/PdfDocument.php) · Example with an injected `Pdf` factory and iterable report rows.

```php
$report = $pdf->table('Sales', $rows)
    ->paper('a4')->orientation('landscape')
    ->margin(12)->footer('Page {page} of {pages}');
return $report->download('sales.pdf');
```

- `__construct(string $html, ?Storage $storage = null)` — Supply HTML and optional storage. Use the Pdf factory for application code.

- `__clone()` — Clear the cached PDF bytes when PHP clones the document.

- `paper(string $paper): PdfDocument` — Select A3, A4, A5, Letter or Legal. Starts at A4.

- `orientation(string $orientation): PdfDocument` — Choose portrait or landscape. Starts in portrait.

- `margin(float $millimetres): PdfDocument` — Set the page margin in millimetres, 0–50. Starts at 15.

- `title(string $title): PdfDocument` — Set PDF title metadata.

- `header(string $text): PdfDocument` — Add repeated header text with optional `{page}` and `{pages}` tokens.

- `footer(string $text): PdfDocument` — Add repeated footer text with the same page tokens.

- `logo(string $path, ?string $disk = null): PdfDocument` — Read a JPEG or PNG from a storage path on the default or named disk. Maximum 2 MiB and four megapixels.

- `preview(string $filename = 'report.pdf'): Response` — Return a browser-inline PDF response with a suggested filename.

- `download(string $filename = 'report.pdf'): Response` — Return an attachment response with a suggested PDF filename.

- `save(string $path, ?string $disk = null): void` — Write the PDF to a path on the default or named storage disk.

- `output(): string` — Render and return the PDF bytes. Subsequent calls reuse cached bytes.

### NamedTarget

[`App\Engine\Presentation\NamedTarget`](../../engine/Presentation/NamedTarget.php) · Route resolver used by forms and tables.

- `__construct(Router $router, string $name, array $parameters)` — Look up a route name through the router and store its parameter map.

- `method(): string` — Return the route’s HTTP verb.

- `url(?array $row = null): string` — Generate the URL, optionally filling route parameters and placeholders from a row.

- `static column(array $row, string $name): string` — Read a scalar row value for a placeholder. Missing, empty or dot-segment values raise `LogicException`.

### TableAction

[`App\Engine\Presentation\TableAction`](../../engine/Presentation/TableAction.php) · Row and bulk action configuration used by Table.

- `__construct(string $label, NamedTarget|string $url, string $method, ?Closure $allows, ?string $icon, ?string $confirm = null)` — Store caption, local or named target, verb, optional row predicate, icon and confirmation message.

- `allowed(array $row): bool` — Evaluate the predicate against a row. Defaults to true without a predicate.

- `target(?array $row = null): string` — Resolve the action URL with optional row values.

### TableColumn

[`App\Engine\Presentation\TableColumn`](../../engine/Presentation/TableColumn.php) · Column definition used by Table.

- `__construct(string $name, string $label)` — Set the row field name and display label.

- `display(array $row): string` — Return the formatted cell text for a row.

### TableRelation

[`App\Engine\Presentation\TableRelation`](../../engine/Presentation/TableRelation.php) · Internal batch lookup used by `Table::relationship()`.

- `__construct(QueryBuilder $query, string $foreignKey, string $key, string $value)` — Supply the related query, source foreign key, related key and related display column.

- `load(string $name, array $rows): array` — Add the lookup result to each supplied row under the given name. Missing matches become null.

## Media services

Use the `App\Engine\Media` namespace. Register the invokable handlers on
authorized routes with CSRF checks for writes. See the
[gallery example](../guides/forms-and-tables.md#editor-image-library) and
[attachment setup](../guides/forms-and-tables.md#audio-video-and-documents).

### EditorImages

[`App\Engine\Media\EditorImages`](../../engine/Media/EditorImages.php) · Public editor gallery. GET and POST share a destination.

- `__construct(Application $app, MediaManager $media)` — Use the application for configuration and storage and the media manager for resizing.

- `__invoke(Request $request): JsonResponse` — Read the request fields below. Return JSON with the listing, saved image, deletion confirmation or error message.

| Operation | Request fields | Result |
|---|---|---|
| GET listing | None | `images` sorted by modification time, newest first, plus `limit` in bytes, `formats` and `quality` |
| POST upload | Multipart `image`, optional `optimize=webp` and `quality` from 1 to 100 | New image, HTTP 201 |
| POST replacement | Upload fields plus `action=replace` and stored `name` | Updated image at the same URL |
| POST metadata | `name`, `title`, `alt`, `caption` | Updated image. Each text field accepts up to 500 characters. Omitted fields become empty. |
| POST move | `action=move`, `name`, `folder` up to 60 characters | Updated image. An empty folder unfiles it. |
| POST delete | `action=delete`, `name` | `deleted` contains the removed filename. This deletes the stored file. |

An image includes `name`, `src`, `thumbnail`, `original`, `title`, `alt`,
`caption`, `folder`, `size` in bytes and `modified`. The thumbnail can be null.
The listing also includes `usage`. Removing an image from the editor body
only removes that occurrence.

### EditorAttachments

[`App\Engine\Media\EditorAttachments`](../../engine/Media/EditorAttachments.php) · Attachment endpoint for audio, video and files.

- `__construct(Application $app)` — Supply the application to resolve the attachment directory.

- `__invoke(Request $request): Response` — POST a multipart `attachment` up to 10 MiB for JSON containing `name`, `title` and MIME `type`. GET with `file` set to the returned name for the file response.

### ImageUsage

[`App\Engine\Media\ImageUsage`](../../engine/Media/ImageUsage.php) · Call `$usage->sync($key, $html)` after saving an article and `$usage->sync($key, "")` on deletion.

- `__construct(Application $app)` — Resolve the usage index through the application.

- `sync(string $document, string $html): void` — Replace the indexed paths for one nonempty document key. Include tenant, record and field in the key.

- `counts(): array` — Return image paths mapped to the number of indexed documents containing each path.

### MediaManager

[`App\Engine\Media\MediaManager`](../../engine/Media/MediaManager.php) · For private model attachments, configure `media.disk` and save the owner before attaching files.

- `__construct(Storage $storage, Config $config)` — Supply storage and application configuration.

- `attach(Model $owner, UploadedFile $file, ?int $thumbnail = null): string` — Store an uploaded file up to 10 MiB for the owner. Optionally generate a PNG thumbnail using the given maximum edge. Return the attachment ID.

- `attachments(Model $owner): array` — List the owner’s stored attachment IDs.

- `download(Model $owner, string $id, bool $thumbnail = false): StreamResponse` — Stream the attachment by owner and ID. Pass true to request its thumbnail.

- `remove(Model $owner, string $id): bool` — Delete the thumbnail and original. Return the result of deleting the original.

- `resize(string $data, int $maxEdge, bool $webp = false, int $quality = 85): string` — Decode PNG, JPEG or WebP bytes up to 12 megapixels with GD. Limit the longest edge to 1–4,096 pixels. Return PNG bytes or request WebP with a quality setting.

## Shared documents

Use `App\Engine\Collaboration`. First [enable the feature and apply migrations](../guides/forms-and-tables.md#shared-editor-collaboration).
The following example uses the injected service and authenticated identity.
Keep the version from the read that supplied the draft.

```php
$key = ['document' => 'article:42:story'];
$state = $team->read($actor, $key);
if ($state['version'] === 0 && $state['permissions']['save']) {
    $saved = $team->write($actor, $key + [
        'action' => 'save', 'version' => 0, 'content' => '<p>First draft</p>',
    ]);
}
```

The [migration](../../engine/Collaboration/Database/Migrations/2026_12_15_000100_create_editor_entries.php)
uses the framework’s schema builder. Its `up(Tables $tables): void` method
creates `editor_entries`. Its `down(Tables $tables): void` method drops the
table, including all shared history. Use the migration commands in the
setup guide.

### Collaboration

[`App\Engine\Collaboration\Collaboration`](../../engine/Collaboration/Collaboration.php) · The service scopes entries to the tenant and document. `Collaboration::TABLE` is `editor_entries`.

- `__construct(ConnectionManager $connections, Authorizer $access, TenantContext $tenants, ?Config $config = null)` — Supply database connections, an authorizer, the tenant context and optional configuration for retention.

- `participants(Closure $directory, ?Notifications $inbox = null, ?Mailer $mailer = null): void` — Register `fn(string $document): iterable` returning authorized Identity objects. Optionally supply the framework inbox and mailer. See [delivery configuration](../guides/forms-and-tables.md#mentions-notifications-and-review).

- `read(Identity $actor, array $data): array` — Pass the signed-in actor and the document query described below. Returns state, content or review data.

- `write(Identity $actor, array $data): array` — Pass the signed-in actor and an action payload. Returns an action-specific result. Invalid requests raise `HttpException`.

### EditorEndpoint

[`App\Engine\Collaboration\EditorEndpoint`](../../engine/Collaboration/EditorEndpoint.php) · The built-in route accepts GET and POST at `/editor/collaboration`.

- `__construct(Collaboration $service)` — Supply the configured Collaboration service.

- `__invoke(Request $request, Identity $identity): JsonResponse` — Pass the current request and identity. GET delegates to read and POST delegates to write. Returns JSON and preserves HTTP error status codes.

#### Collaboration requests

Every request includes `document`, a nonempty key of up to 255 characters.
Use a stable key for each field. IDs below are server-issued entry IDs.
Send the current CSRF token with HTTP writes.

GET with only `document` returns `version`, `permissions`, `comments`,
`changes`, `revisions`, unread comment IDs in `notifications` and display
names in `mentions`. Add `id` to read content. For a change ID, add
`blocks=1` for block pairs or `blocks=characters` for character edits.

| POST action | Additional fields | Result |
|---|---|---|
| `save` | `version` and UTF-8 HTML `content` up to 1 MiB | Saved `id`, new `version`, cleaned `content` |
| `restore` | Current `version` and revision `id` | New revision containing the selected content |
| `suggest` | Existing `version` and proposed HTML `content`, up to 1 MiB | Change `id` and base `version` |
| `accept` | Change `id`, current `version`, optional `choices` and `mode=characters` for character decisions | New revision or rejection when all changes are declined |
| `reject` | Change `id` | Current `version` and `decision=reject` |
| `comment` | `content` up to 4,000 characters, selected `anchor` up to 1,000 characters and optional positive `position` | Comment `id` |
| `reply` | Original comment `id` and `content` up to 4,000 characters | Reply `id` |
| `resolve`, `reopen` | Original comment `id` | Boolean `resolved` |
| `read` | Comment or reply `id` | `read=true` for this actor |
| `presence` | Optional `version` and cursor `position`, both default to zero | `channel`, `version`, `permissions`, latest revision ID in `latest` and other active `people` |

An outdated revision can return HTTP 409. Compare the latest revision before
retrying. Invalid data can return 422. See the [role and permission table](../guides/forms-and-tables.md#shared-editor-collaboration).

### BlockReview

[`App\Engine\Collaboration\BlockReview`](../../engine/Collaboration/BlockReview.php) · Use the original and proposed HTML stored by the service. Submit one binary digit per pair in order, including unchanged pairs.

- `static pairs(string $base, string $proposal): array` — Return a list of `before` and `after` HTML blocks.

- `static select(string $base, string $proposal, mixed $choices): string` — Pass a string such as `"10"` to take the proposed first block and retain the original second block. Return cleaned HTML.

### CharacterReview

[`App\Engine\Collaboration\CharacterReview`](../../engine/Collaboration/CharacterReview.php) · Use for edits within the same markup structure. For larger or structural edits use block review.

- `static review(string $base, string $proposal, mixed $choices = null): array` — Supply two HTML strings, up to 128 KiB combined and 1,000 changed graphemes. Omit choices to inspect the proposal. Pass one binary digit per edit to select original (0) or proposed (1) text. Returns `characters` with before, after and context plus the resulting `content`.

## Browser API

Import the editor from `/assets/core/js/laika-editor.js`. See the
[standalone example](../guides/forms-and-tables.md#editor-presets-and-standalone-mounting).

- `mountEditor(input, settings = {})` takes a mounted textarea and an options object. Returns `{editor, root, destroy}`. The editor is a Tiptap instance. The root is the wrapper element. Call `destroy()` to restore the textarea.
- `presets` exposes the compact, article and document defaults. Use `{preset: 'article'}` to choose one.
- `enhanceArticle(root, {translate = key => key} = {})` from `laika-article.js` enhances a published article element in place. The optional translator maps a label to display text.
- `embedSource(href)` from the article module returns a supported embed URL or null.

| Standalone settings | Values |
|---|---|
| `preset`, `toolbar`, `height`, `theme` | Preset name, toolbar name or list, pixel height and editor theme identifier |
| `locale`, `labels` | Locale and English-to-localized label map |
| `wordCount`, `readingTime`, `templates`, `blockEditing`, `outline`, `devicePreview`, `contextMenu` | Boolean switches matching the Form methods |
| `autosave`, `draftKey` | Interval in seconds and browser draft key |
| `seo` | Array of title and description field names in the surrounding form |
| `csrf`, `imageLibrary`, `attachments` | CSRF token and resolved endpoint URLs |
| `mediaProvider` | Async function receiving `{input, data, signal}`. See [provider requests and results](../guides/forms-and-tables.md#custom-image-providers). |
| `collaboration`, `document`, `live`, `socket` | Resolved HTTP endpoint, stable document key, polling seconds and WebSocket URL |
| `comments`, `trackChanges`, `revisionHistory`, `authorAttribution` | Boolean collaboration controls |

Register `laika:editor:configure` before mounting to add actions and blocks.
See [plugin callbacks and lifecycle events](../guides/forms-and-tables.md#extending-the-editor).

## Enhanced table API

Use the [inventory examples](../guides/forms-and-tables.md#table-gallery)
with the existing `DataTable` and `Table` classes. All fluent methods in
the following tables return the same `Table`. The TableFeatures trait is
included by Table. Applications call these methods directly.

### Definition and layout

`DataTable::fromModel(QueryBuilder $query, Model $model, array $columns, ?Request $request = null): Table`
checks the supplied names against model attributes. Use
`DataTable::fromSchema(QueryBuilder $query, Schema $schema, array $columns, ?Request $request = null): Table`
for schema fields. Both are instance methods. Pass an explicit list of
readable fields, starting with a unique database key.

| Table method | Behavior |
| --- | --- |
| `preset(string\|Closure $name)` | Choose `modern`, `compact`, `comfortable` or `spacious` for responsive AJAX with fullscreen. Alternatively pass `fn(Table $table) => ...` to reuse a definition. |
| `responsive()`, `fullscreen()` | Card layout in narrow containers and an expand button. |
| `resizable()` | Enable draggable headers, resize grips and column settings. |
| `freeze(string $column, string $side = 'left')` | Pin a declared column on the left or right. |
| `states(string $empty, string $error)` | Empty result and AJAX failure messages. |
| `bengali()` | Bengali control labels. Supply your own field and action names. |
| `rowNumbers()` | Add the page-relative ordinal with the page offset to the key cell. |
| `rowClass(Closure $class)` | Return CSS classes from `fn(array $row): string`. |
| `columnPlugin(Closure $configure)` | Configure the last `TableColumn`. Its `formatter` receives value and row and returns escaped display text. |
| `image(int $size = 40)`, `avatar()` | Render an image URL at the specified width in pixels or render initials from a name. |
| `boolean()`, `toggle()` | Show a truth indicator or a switch. An editable switch submits `1` or `0`. |
| `progress(int $maximum = 100)`, `rating(int $maximum = 5)` | Render numerical progress or stars, capped at 20 stars. |
| `date(string $format = 'Y-m-d')`, `relativeTime()` | PHP date format or a browser-relative time from an ISO date. |
| `copyable()`, `link()`, `file()` | Copy text, open a URL or offer a download. Use trusted HTTP(S) or local URLs. |
| `tags()`, `color()`, `sparkline()` | Comma-separated labels, six-digit hex swatch or a series of comma-separated numbers. |
| `qrCode(int $size = 96)` | Generate a QR image locally on demand at the requested pixel width. Keep values short enough for QR capacity. |

### Queries, edits and actions

| Table method | Behavior |
| --- | --- |
| `advancedFilters()` | Enable conditions on declared database columns. |
| `filterPreset(string $label, array $rules)` | Add a shortcut applying a list of rule tuples. |
| `multiFilter(string $column, array $groups)` | Group labels mapped to lists of allowed string values. |
| `filterPlugin(string $name, Closure $apply)` | Return a scoped builder from `fn(QueryBuilder $query, string $value): QueryBuilder`. Validate the value. |
| `multiSort()` | Ordered list of distinct sortable columns, with the key breaking ties. |
| `savedViews(string $key, ?string $endpoint = null)` | Scope local views or supply a named POST route for database storage. |
| `tree(string $parent)` | Toggle children whose parent key is on this page. Keep families together. |
| `children(Closure $load)` | Return a list of associative rows of scalars or null for a nested table. Preload data to avoid per-row queries. |
| `reorderable(string $endpoint, array $parameters = [], string $column = 'position')` | Drop a row to POST the page's `order[]` keys to a named route. Validate permissions and save positions there. Applies with default sorting. |
| `inputType(string $type)` | Use text, number, date, time, email, color or datetime-local on the current editable column. |
| `inlineForm(Closure $make)` | Receive the row and return a Form with unique field IDs. The editable column supplies the destination. |
| `createForm(Form $form)`, `bulkFields(Form $form)` | Render a creation form or embed controls in the bulk form. Validate all inputs in the application handler. |
| `versioned(string $column)` | Include the declared revision as `_version` on inline and row changes. |
| `actionMenu()` | Show permitted actions in a popover from the menu button or right-click. Use the `group` argument of `action()` for headings. |
| `selectAllMatching()` | Offer an explicit all-matching checkbox alongside cross-page selection. |
| `summary()`, `subtotals()` | Summary cards over all filtered records and subtotals for visible group segments. |
| `chart(string $category, string $measure)`, `pivot(string $row, string $column, string $measure)` | Sum a numeric measure over the current page, as a bar chart or two-dimensional matrix. |
| `selectableExports()` | Include the selected keys and visible columns in export links. Without a selection the download includes all matches. |
| `pdfReport(Closure $make)` | Build a PdfDocument from `fn(iterable $rows): PdfDocument`. The first row contains labels. Use the Pdf template or table factory. |
| `simplePagination()` | Previous and Next using offsets and a one-row probe. Skips the total query. |
| `cursorPagination(?string $column = null, string $direction = 'asc')` | Seek by a non-null database column with the unique first key as the tie-breaker. Defaults to that key alone. Use `asc` or `desc`. The default still provides exact totals. |
| `withoutTotal()` | Skip the count. JSON returns `total: null`. Offset pages also return `hasMore`. |
| `estimatedTotal(int\|Closure $estimate)` | Supply a nonnegative estimate or `fn(QueryBuilder $filtered): int`. Marks JSON with `estimated: true`. A lookahead row decides whether Next is available. |
| `cacheTotal(Cache $cache, string $scope, int $seconds = 60)` | Cache the total separately from rows across pages. Scope by tenant, user permissions, connection and dataset revision. |
| `jumpToPage()` | Add a numbered page input to exact offset pagination. |
| `paginationPreset(string $style)` | `standard` shows nearby numbers, `compact` shows Previous and Next, `full` adds First, Last and a page input for numbered pages. |
| `infiniteScroll()`, `virtualScroll(int $pages = 3)` | Infinite scrolling appends cursor pages. Virtual scrolling retains 3–20 pages and reloads evicted rows when reversing. Use uniform-height rows. Add `withoutTotal()` to avoid counting each chunk. |
| `diagnosePagination(PaginationDiagnostics $diagnostics)` | Record page and exact count timings plus index hints in a request-local collector. |
| `cache(Cache $cache, string $scope, int $seconds = 60)` | Cache the page and aggregates. Include user, tenant, permissions, data revision and formatting version in the scope. Rotate it after writes. |
| `highlightChanges()`, `socket(string $url, string $channel)` | Highlight changed rows on refresh. Subscribe to refresh hints through the [optional relay](../guides/forms-and-tables.md#websocket-updates-and-offline-work). |

`rules`, `order`, `facets` and `custom` are JSON query parameters. Each
accepts up to 20 entries. Use `["and","stock","between","5","20"]` for one
rule. Combine rules in a list using `and` or `or` with SQL precedence.
Operators include `equals`, `not`, `contains`, `between`, `empty`, `gt` and `lt`.
Use empty strings for unused values. Example parameters before URL encoding

```text
rules=[["and","stock","lt","20",""]]
order=[["price","desc"],["name","asc"]]
facets={"category":["Tea","Coffee"]}
custom={"minimum":"10"}
```

Use `ids[]` and `columns[]` for export selection, up to 900 entries per
list. Keep the overall request within server limits.

### Storage and worker contracts

- `Form::controls(bool $validate = false): string` renders the inner fields without a form tag, CSRF input or submit button.
- `Table::checkVersion(Request $request, string|int $version): void` is static and raises HTTP 409 on a stale or missing version.
- `$table->pageQuery(): QueryBuilder` returns the ordered, bounded query including any lookahead row. Use `compile()` to inspect its SQL. A previous page is fetched in reverse order and reversed for display by `data()`.
- `new PaginationDiagnostics(Connection $connection, float $slowMs = 100)` uses the same connection as the table. `entries(): array` returns records containing `operation`, `milliseconds`, `offset`, `order` and `warnings`. [Large table examples](../guides/forms-and-tables.md#paginating-millions-of-rows) explain the warnings.
- `$table->matching(): QueryBuilder` returns the filtered query before pagination.
- `$table->matchingBatches(string $action): Generator` checks the bulk predicate and yields up to 100 rows per batch using the unique key. Use an unordered, unpaginated source.
- `Table::writeCsv(iterable $rows, resource $output): void` writes formatted string rows to a writable stream with spreadsheet formula escaping.
- `new TableViews(Connection $db)` uses the chosen connection. `TableViews::install(Tables $tables): void` creates the optional table. `respond(Request $request, string $workspace, string $user, string $table): JsonResponse` reads or replaces views through a protected POST.
- `new TableWork(string $task, array $context, string $format = 'csv', ?string $disk = null, ?string $recipient = null, ?string $action = null)` takes a trusted TableTask class name and scalar or null context values. Choose csv, xlsx or pdf. An action selects bulk processing.
- `$work->run(Container $container, Cache $cache): void` rebuilds the definition, applies batches or stores `reports/{id}.{format}` and optionally queues email. `TableWork::progress(Cache $cache, string $id): mixed` reads status by `$work->id`. Expect null before processing or after expiry. Status includes state, done, total and path for 24 hours. Row counts apply to bulk work.
- `TableTask::table(array $context): Table` rebuilds an authorized table. `TableBulkTask` extends this contract with `apply(string $action, array $rows, array $context): void`. [Queue and scheduling examples](../guides/forms-and-tables.md#queue-bulk-work-and-reports) cover worker setup.

### Table browser events

`laika-ui.js` automatically mounts server-rendered tables. For dynamically
inserted markup import `mountTable` from the same ES module and call
`mountTable(section)` once the section is connected. Listen for
`laika:mounted`, cancelable `laika:beforeload` with `detail.address`,
`laika:updated`, `laika:error` and `laika:dispose`. Dispatch `laika:publish`
on the table after a successful application write to notify other connected
views on the same channel. Only refresh hints travel through the relay.
