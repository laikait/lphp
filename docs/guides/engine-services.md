# Engine services on beta

These experimental APIs use the existing container. Inject the classes below
in application code. Only the five features in the first section use activation
switches. Other services run when called or when their configuration enables
them. Configuration examples use PHP files returning arrays under `config/`.
Rebuild cached configuration after changing those files.

## Feature management

```sh
php laika engine:list
php laika engine:status Notifications
php laika engine:enable Notifications
php laika engine:check
php laika migrate --pretend
php laika migrate
php laika engine:check
```

Accounts, Notifications, Transfers and Workspaces use the default SQL connection. Icons
needs no tables. Activation validates dependencies and records a switch on
this installation. Review the migration plan before running it because it
includes other pending migrations too. The check exits nonzero for invalid
module configuration, unmet dependencies or pending migrations. An application
with no SQL features can run without a database. Use `localization.store` set
to `files` to opt out of the default translation table.

`php laika engine:disable Notifications` keeps existing data. Use the
[feature guide](starter-modules.md) for routes and prerequisites. Application
copies with matching IDs remain application modules and use `module:*` commands.

## Migrations and activity

`php laika make:migration --table=product` generates a timestamped
`*_create_product.php` migration in Shared. Add `--module=Billing` to target
Billing. The table name is used exactly as supplied. Start with a lowercase
letter and use lowercase letters, digits and underscores up to 63 characters.
The migration creates `product` with an ID column and drops it on rollback.

For automatic per-record audit history, enable `workflows.enabled` and run
migrations on the connection used by the repository. Construct the source
for each authenticated operation and pass it to your repository.

```php
use App\Engine\Activity\ActivitySource;
use App\Engine\Database\SqlSource;
use App\Engine\Workflow\AuditHistory;

$source = new ActivitySource(
    new SqlSource($db),
    new AuditHistory(),
    $identity->id,
    ['products' => ['name', 'price']],
);
$history = (new AuditHistory())->forEntity($db, 'products', $id);
```

The audit row and the insert, update or delete share a transaction. Only
listed columns enter snapshots. Tables outside the map pass through. Direct
SQL and bulk writes bypass this adapter. Use a stable primary key.

## Settings and tenant resources

Return `['enabled' => true, 'overrides' => ['Billing' => ['currency' => 'BDT']]]`
from `config/settings.php` and run migrations. Inject `App\Engine\Settings\Settings`.
Use `set('Billing.tax', 0.15)`, `get('Billing.tax', 0.0)` and `forget('Billing.tax')`.
Use JSON-compatible values. Overrides win over stored values. Reads use a
60-second cache. Writes invalidate the key and must run outside transactions.
These settings are application-wide.

For tenant-specific resources, return a map in `config/tenants.php`.

```php
return [
    'acme' => [
        'connection' => 'acme_sql',
        'disk' => 'private',
        'settings' => ['currency' => 'BDT'],
    ],
];
```

Inside a verified `TenantContext::run` callback, inject
`App\Engine\Tenancy\TenantResources`. Its `table('products')` applies a
`workspace_id` condition. Supply the workspace ID on inserts with
`$scope->row($values)`. Use `connection()` only for operations you scope
yourself. Provision each named database separately. `put('a.txt', $text)`
and `get('a.txt')` use a workspace prefix. `setting('currency')` reads the
tenant configuration. Missing context or disk/connection names fail closed.

## Notifications and real-time events

Inject `App\Engine\Notifications\Channels`. Call `email($to, $title, $message)`
through the configured mailer. The other methods use the following JSON
contracts. Each gateway accepts an HTTPS POST and returns a 2xx status.

| Method | Key in config/gateways.php | JSON fields |
|---|---|---|
| `sms($to, $message)` | `sms` | to, message |
| `webhook($recipient, $title, $message)` | `webhook` | recipient, title, message |
| `realtime($channel, $title, $message)` | `websocket` | channel, event set to notification, data containing title and message |

Each key maps to `['url' => 'https://gateway.example.org/send']` with an
optional bearer `token` from deployment configuration. Use a public HTTPS
gateway with redirects disabled. The gateway manages WebSocket clients and
subscription authorization. Call channels after commit or from a queued job.
Inbox writes stay independent of external delivery.

Inject `App\Engine\Realtime\Events` for `broadcast($channel, $event, $data)`
or return `$events->stream($iterable)` from an authorized HTTP route for SSE.
Yield arrays such as `['id' => '42', 'event' => 'progress', 'data' => 75]`.
Your application supplies the live event source and handles replay.

## Media

Set `media.disk` to a private disk. After authorizing access to a saved model,
use `App\Engine\Media\MediaManager` to call `attach($model, $upload, 320)`,
`attachments($model)`, `download($model, $id, thumbnail: true)` and
`remove($model, $id)`. The ID belongs to the model class and primary key.
Use globally unique model IDs when sharing a disk across tenants. Originals
are limited to 10 MiB. Omit the last attach argument for arbitrary files.
GD handles PNG, JPEG and WebP thumbnails up to 12 megapixels of input.
`resize($bytes, 320)` returns PNG bytes. Delete related files when retiring a model.

## HTML and PDF

Enable both `app.debug` and `observability.toolbar` locally. The expandable
panel shows elapsed time, peak memory, modules and profiler timings on
successful HTML pages with a closing body tag. Leave it off on public sites.

For the fluent API, reusable views, bulk actions, uploads and exports, see
[Forms and data tables](forms-and-tables.md). The original methods on
`App\Engine\Presentation` services remain available.

- `FormBuilder` renders scalar schema fields, a CSRF token and validation
  messages. Call `render($schema, $request, '/save', $values, validate: true)`
  after a failed submission. Use the usual CSRF protection and
  `$schema->deserialize($values)` on submit. Use a dedicated input schema
  excluding secrets and internal fields.
- `DataTable` accepts a pre-scoped query and trusted column lists. Call
  `page($query, ['id', 'name'], ['name'], search: $term, sort: 'name', page: 2)`.
  Pass exact-match `filters` as a column/value map. The first column should be
  unique for stable ordering. The response includes total, page, perPage and
  rows. Page size is limited to 100.

## PDF reports

Inject `App\Engine\Presentation\Pdf` in a handler. Dompdf is a runtime
dependency and ships with `composer install --no-dev`. PHP's `dom` extension
is required.

### Render an invoice

The bundled [invoice template](../../engine/Template/Defaults/reports/invoice.twig) accepts
display-ready amounts. Calculate totals in the billing application and authorize
access to the invoice before passing its data to the template.

```php
$invoice = [
    'number' => 'INV-0142',
    'seller' => 'Juniper Studio',
    'customer' => 'Meadow & Co.',
    'issued' => '14 Dec 2026',
    'due' => '28 Dec 2026',
    'currency' => 'BDT',
    'total' => '9,600.00',
    'note' => 'Please include the invoice number with your payment.',
];
$items = [
    ['description' => 'Photography', 'quantity' => 8, 'unitPrice' => '1,200.00', 'amount' => '9,600.00'],
];

$document = $pdf->template('reports/invoice', compact('invoice', 'items'))
    ->paper('A4')
    ->orientation('portrait')
    ->margin(15)
    ->footer('Page {page} of {pages}');

return $document->download('invoice.pdf');
```

Use `template('@Billing/invoice', $data)` for a module template. Both PHP
and Twig use the same template lookup as web pages. Use `html($markup)` for
trusted application HTML. Escape dynamic values, keep Twig autoescaping
enabled and put print styles in the template. Embedded PHP, JavaScript and
remote resource loading are disabled. Images in markup use data URIs.
Dompdf renders print HTML and CSS. Use tables for columns and keep each
table row short enough to fit on a page.

### Layout and output

Each layout method returns a new document. Keep the returned value. Available
paper sizes are A3, A4 (default), A5, Letter and Legal. Choose portrait or
landscape and a uniform margin from 0 to 50 mm. Allow the builder to set
page dimensions and margins by leaving `@page` out of template styles.

```php
$branded = $document->title('Invoice INV-0142')
    ->logo('branding/logo.png', 'private')
    ->header('Juniper Studio')
    ->footer('Page {page} of {pages}');

$branded->save('invoices/INV-0142.pdf', 'private');
return $branded->preview('invoice.pdf');
```

The optional disk argument defaults to the application storage disk. Use a
private disk for invoices. Logos must be PNG or JPEG, at most 2 MiB and four
megapixels. Headers and footers are single lines of plain text on every page.
Use `{page}` and `{pages}` for the current and total page numbers.

`preview()` returns an inline HTTP response. `download()` requests an
attachment. Both default to `report.pdf` and accept letters, digits, hyphens
and underscores followed by `.pdf`. `output()` returns binary PDF bytes for
attachments or other processing. Rendering is buffered in memory and reused
for subsequent output calls on the same document.

For simple reports, `$pdf->report('Sales', [['Item', 'Price'], ['Tea', 25]], 'sales.pdf')`
still returns a download. Use `$pdf->table('Sales', $rows)->preview()` for
the same layout with a different output. Table values are escaped as text.
