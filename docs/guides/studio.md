# LPHP Studio

Studio is a local module builder, editor and development console. It runs
without booting application modules, so you can edit a module with a PHP error. Generated modules run without Studio.

## Start in a trusted development checkout

Install the project’s Composer dependencies including development packages.
Use PHP CLI with `proc_open`. To start Studio, run this in the project root.

```sh
php laika studio:serve
```

Open the **full URL printed in the terminal**. It contains the private key
for this run. Studio listens on `127.0.0.1:8787`. To choose a different port,
use `php laika studio:serve --port=8790`. Stop it with Ctrl+C.

Laika still loads project configuration. If that fails, use
`php tools/studio/serve.php 8787` to start the same local server directly.

Studio writes executable PHP using your operating system account. Keep the
link private and avoid port forwarding. Run it only on a local development
machine. The runtime inspector, commands and API client boot project code.
Check your application environment and database connection before running
them. Studio does not override production restrictions or pass `--force`.

The editor bundle is included. Node is only needed to rebuild it or run the
browser tests. ZIP operations require PHP's ZipArchive. The PHP parser,
formatter and test runner come from the Composer development installation.

## First project

1. Choose **New module** and **Catalog template**. This starts a Product
   module with a name, decimal price and status. Other starting points include
   Blank, Standard, CRUD, REST API, Task template, Blueprint and Duplicate.
2. Open **Module information and dependencies**. Set the version and description.
   Enter one required module per line, for example `Billing ^1.2`. For a
   grouped module such as `Shop/Product`, include `modules/Shop` in
   `modules.paths` in `config/modules.php`. Studio leaves that file alone.
3. Check the desired components. Standard modules use Laika's starters.
   CRUD adds a generated handler, schema and blueprint. Enable **Generate a
   module boot test** to add a PHPUnit test. **Generate a sample record**
   creates a seeder that inserts one row only when the table is empty.
   Supply required foreign IDs yourself in a custom seeder.
4. Choose a route prefix, layout and permissions. The default product route
   is `/products`. Use `api/products` for a prefixed route. For JSON alone,
   check **JSON only**. A new role receives the generated capabilities.
   Assign the role to users in your application.
5. Drag field rows into order. Select **Edit** next to each column to set
   its form control, section, label, options, search, filters, visibility in
   the summary and editability. Use **Preview layout** for a rough preview.
   **Save blueprint** downloads the settings for reuse.
6. Choose **Preview files**, inspect the PHP and SQL schema definitions and
   apply the changes. Studio checks PHP syntax and JSON before writing.
7. Open **Commands**. Check `module:list`, `route:list`, `migrate:status`
   and `migrate --pretend`. Review the pending SQL. Running `migrate` applies
   **all pending migrations** on the default connection. Running
   `migrate:rollback` reverses the **entire last batch**. Use `db:seed` for
   one selected module. These operations require separate confirmation.
8. Under **Tests**, select the module and run `test:module`. Start the normal
   development application separately with `composer serve`. Open the generated
   route as a user with the appropriate [permissions](../reference/auth.md).

## Visual template builder

<!-- {% raw %} -->

Open **Templates** in the sidebar or **Design view** from a module's editor.
Choose a module, give the view a filename such as `invoice`, and start from
**Invoice layout**, **Simple page** or **Blank page**.

- Insert titles, headings, text, columns, tables, callouts, dividers, local
  images and links. Drag a block in the list or preview, or use the arrow
  buttons. Select a block to edit it. Undo and redo cover layout edits.
- Use `{{number}}` and `{{customer.name}}` to bind scalar values and nested
  arrays. The generated PHP view escapes them with LPHP's `$e` helper.
  Enter table columns as a comma-separated list of keys such as
  `description, quantity, amount`. Tables iterate over `$rows`.
- Adjust the accent and spacing, switch between desktop and mobile width,
  and edit the preview's sample JSON. Images show a placeholder. The sample
  data stays out of the generated PHP and layout files.
- To create a sign-in-required page, supply an unused GET path such as
  `/billing/summary`. The preview includes a new HTTP handler and the
  registration in `module.php`. Pass real application data in the handler
  when the view needs it. Leave this field blank to generate only the view.
- Review and apply the diff. Commit both `Templates/invoice.php` and
  `Templates/invoice.studio.json`. Reopen the design from the dropdown or
  use **Copy to module**. Studio checks the source hash before regenerating.
  Save under another name if the PHP was customized. Use the source editor
  for handwritten views and Twig. Unapplied design edits are temporary.

For example, a handler can render the saved layout with the module's ID.

```php
$html = $this->templates->render('@Invoice/invoice', [
    'number' => 'INV-204',
    'customer' => ['name' => 'Northwind Studio'],
    'due' => '15 Jan',
    'rows' => [['description' => 'Design', 'quantity' => 2, 'amount' => '$360']],
    'total' => '$360',
]);
```

**Save as template** in the module wizard saves a reusable set of components,
form settings and fields in browser storage for this Studio origin. Choose it
under **Start from** and set the new module name, table and route. Export the
JSON for use with **Blueprint** in another browser or on another port.
Do not include secrets or private records in saved presets.

<!-- {% endraw %} -->

## Working across modules

Expand a sidebar group to see nested modules. Drop a module on a group or
on **Application modules** to open a move preview. **Rename / Move** also
accepts new group paths. Review and confirm before any files move.

**Dependencies** shows literal requirements. Select the owning module and
target, set a version constraint, then review the addition, change or removal.
Studio checks local versions and cycles in the detected graph. Check generated
changes and run `php laika module:list` after editing. Use the source editor
for computed declarations, optional dependencies and external modules.

**Git** reads status and staged and unstaged diffs for the selected module
using the installed Git CLI. Untracked files appear in status. Studio does
not stage, commit, push or discard changes.

## Schema and form design

- New tables get an auto-incrementing id. Optional timestamps are maintained by
  the generated handler in UTC. Soft deletes add `deleted_at`, set it on
  deletion and exclude deleted rows from the generated queries.
- Use a bigInteger with **References** set to the parent table for a foreign
  key to its id. Add a unique index for one-to-one. A pivot table creates two
  foreign keys and a unique pair. Referenced tables must exist first. The
  generated dropdown lists up to 500 IDs. Pivot migrations leave association
  editing to the application.
- Composite indexes take comma-separated column names. Use 0 or 1 for boolean
  defaults. Text columns have no portable SQL default or index.
- **Database** uses the default application connection. Browse columns,
  relationships and records in pages of 25. Common sensitive column names are
  omitted. Other fields may still contain private data. Use a development copy.
  **Compare blueprint** shows database and blueprint types side by side.
  **Build from table** infers fields for a new module and skips table creation.
  Verify the generated types, defaults, constraints and id generation. SQLite
  often stores different logical types using the same underlying type.
- In **Database → Relationships**, drag table headers or focus one and use
  the arrow keys. **Draft migration** creates a draft for a new child table
  or a many-to-many junction. Choose parents with compatible integer IDs.
  Review the PHP before saving. The diagram never runs a migration.
- In **Database → Alter table**, add or rename columns, create or drop
  indexes, or drop a column. For composite indexes enter columns in order.
  Dropping a column requires typing `table.column` and produces a forward-only
  migration. Back up the database first. Update affected code separately.
- In a CRUD field's **Edit** dialog, set numeric bounds, text lengths,
  required values or formats (email, HTTP/HTTPS URL, letters or slug).
  Generated handlers validate submissions and return HTTP 422 on failure.
  Older handlers need validation logic before they can use these rules.
- Sections with different names can be presented as tabs or steps. Use
  `status=active` on a nullable field to make it conditional. Use comma-separated
  choices for radio buttons and selects. Read-only fields need a database default
  or permission to store null. Search uses string and text fields.
- Rich text uses LPHP's editor and HTML cleaner. Repeated values are JSON.
  Use text columns for these controls. Custom controls get a PHP partial under
  `Templates/Fields/`. The control must submit the configured field name.
- Image uploads support JPEG, PNG and WebP. File controls also accept PDF
  and plain text. They need PHP fileinfo and writable default storage. The
  generated handler stores a path and limits files to 5 MB. Add project-specific
  download rules and cleanup of replaced files before deployment.
- A navigation partial is generated at `Templates/navigation.php` for HTML CRUD.
  Include it from your own menu and apply your visibility rules. The generated
  model uses typed nullable properties. The handler uses LPHP's query builder.

### Generated HTTP contract

For Product the default permission is `products.manage`. With separate
permissions, use `products.view`, `products.create`, `products.update` and
`products.delete`. Guests receive 401. These grants cover all rows. Add row
and tenant rules as required. The normal CSRF checks apply to writes.
Send `Accept: application/json` for JSON from an HTML-enabled handler.

| Operation | Request |
|---|---|
| List 25 records | `GET /products?page=1` |
| Search enabled fields and filter status | `GET /products?q=desk&filter_status=active` |
| Fetch a record as a list | `GET /products?id=1` |
| Create | `POST /products` |
| Replace editable fields | `PUT /products?id=1` |
| Delete | `DELETE /products?id=1` |

## Nested groups and repeated names

Enter a path such as `Billing/Invoice` or `Europe/Accounting/Invoice` in
**Module name**. Studio shows the runtime ID before generation. Select
**Include groups in the module ID** to qualify a new module immediately.
Studio selects it automatically when the short ID is already in use.

| Example creation order | Runtime ID | Standard HTTP route |
|---|---|---|
| `Billing/Invoice` | `Invoice` | `/invoice` |
| `Europe/Accounting/Invoice` | `Europe_Accounting_Invoice` | `/europe-accounting-invoice` |

A qualified ID comes from the full path joined with underscores. Commit the
`module.qualified` marker with the module. Removing the first module leaves
the second ID stable. A marker alone makes the ID path-dependent.
Studio's identity file pins the ID independently of the directory.

To enable all local groups, set `paths` in `config/modules.php` to
`['modules/**']`. Keep any other external roots you need. To enable selected
groups, list each immediate parent directory explicitly. Check the resulting IDs with `php laika module:list`.

If two existing handwritten modules share an ID, open the new grouped
module and choose **Module details → Review ID change**. This operation only resolves duplicate IDs before the application can boot. Review the marker
before applying. Check dependencies, configuration, templates, assets and
migration history yourself before using a changed ID. Studio leaves these
references untouched. Choose distinct tables and routes for custom CRUD
modules.

## Rename or move a module

Open an application module and select **Rename / Move**. Work on a development
copy with no other writers. Preview boots your current app, so resolve any
existing boot errors first. Shared and built-in engine features are excluded.

1. Enter the destination relative to `modules/` and the desired runtime ID.
   Leave the path unchanged for an ID-only rename. Leave the ID unchanged
   to move a module without changing dependencies. For example, move
   `Billing/Invoice` to `Accounting/Invoice` and set the ID to
   `Accounting_Invoice`.
2. Select **Preview rename**. Check the file diffs, remaining text matches
   and migration rows. Studio checks application code under `modules`, `app`,
   `src`, `config`, `routes`, `resources` and `tests`. It updates matching
   namespaces, literal dependencies, template and asset references, supported
   configuration entries, activation settings and Studio blueprints. It can
   add a discovery path to a literal `config/modules.php` array.
3. Type the new runtime ID and select **Apply rename**. Studio rechecks the
   preview, backs up affected sources and migration rows under
   `system/Backups/studio/rename-…`, invalidates the discovery, configuration
   and template caches and starts a fresh application process. It checks the
   installed and enabled module lists and migration status. History updates on
   the default database run inside a transaction. No migrations are executed.
4. Check `php laika module:list`, `php laika migrate:status` and application
   tests. Review dynamic IDs, custom config lookups, queued jobs, serialized
   class names and external consumers manually. Display names, route names,
   URLs and business tables keep their existing names.

Studio restores the changed files on verification failure. The database
transaction and filesystem are separate. A process interruption may require
manual recovery using the backup's `restore.json` and your database backup.
Keep backups private because they can contain configuration values.

Studio creates `module.identity.json` for new application modules and when
first refactoring a legacy module. To assign a UUID to a legacy module without
moving it, keep both fields unchanged. Commit this file with your module.
**Module details** shows the UUID and reserved previous IDs. A duplicate gets
a new UUID. Use the current ID in new code. Registry lookups, dependencies and
the migration runner recognize previous IDs on other installations, including
databases where old migration keys are still stored. Aliases do not redirect
PHP namespaces or arbitrary strings. Deploy the updated source and rebuild
deployment caches together.

## Maintain existing code

Select a module in the sidebar. Studio scans groups recursively
under `modules/`. It skips links and supports UTF-8 PHP,
Twig, JSON, CSS, JS, Markdown, HTML and text files up to 500 KiB. Use
**+ Component** to generate an individual starter, migration or test.

| Shortcut | Action |
|---|---|
| Ctrl or Cmd + K | Search actions and files |
| Ctrl or Cmd + P | Quick open |
| Ctrl or Cmd + Shift + F | Search module source, up to 250 results |
| Ctrl or Cmd + F | Find and replace inside CodeMirror |
| Ctrl or Cmd + S | Review the active edit |
| Ctrl + Space | Complete names and PHP snippets |
| F12 | Find matching declarations in the module index |

Tabs retain unsaved text in the current page. Reloading the page loses drafts.
Use **Format** for PHP or JSON. **Review edits** shows a side-by-side diff.
Saving refuses stale revisions and backs up originals under
`system/Backups/studio/`. **History** loads a backup into the editor for review.
**Reload file** reads the current disk version.

Optional **Type info** uses an installed PHPActor executable. Set
`STUDIO_PHPACTOR` to its absolute executable path before starting Studio.
Each lookup opens a short-lived language server session for the current buffer.
Word completion and symbol search work without PHPActor.

### Regenerate without rewriting custom methods

For a Studio 2 CRUD module choose **Edit blueprint**. Reorder fields, change
form settings or add columns. New columns on an existing table must be
nullable or have a default. Apply the preview to update `builder.json`,
the handler's field definitions and, when selected, model constructor. Added
columns get a later reversible migration. Studio preserves other PHP methods
and stops on conflicting edits to the managed declarations. It leaves the
entry file and customized templates alone. Inspector lists tracked files
that differ from their recorded checksums.

Use a separate migration for changes to existing types, names, constraints
or removed columns. Review rollback code before using it. Dropping a column
discards data. For an older blueprint, load the JSON into the new-module
wizard, review it and choose a new name. Handwritten modules can use the
source editor and component generators without a blueprint. **Module details**
edits literal name, version and description declarations in a returned
closure, including closures with a custom parameter name. Edit computed
declarations in the source editor.

### Routes, access and translations

- **Routes** shows the runtime route list. Add a route with its method, path,
  optional prefix, handler, rate limit, login requirement, existing permission
  and OpenAPI flag. Studio can create the missing handler. It checks route
  names and method/path pairs. Standalone registrations created here can be
  edited or removed while their tracked source is unchanged. Removal keeps
  the handler. Use **Source** for handwritten or customized registrations.
  A standalone HTTP or CLI starter still needs registration in `module.php`.
- **Permissions** lists declarations and adds capabilities or new roles.
  Edit existing role definitions in source. Automatic registration needs a
  returned closure with a `$module` parameter.
- **Translations** compares flat PHP string arrays across locales. Empty
  entries show missing translations. Review before switching locales. Use the
  source editor for nested arrays and computed translations.

## Inspect and run

The dashboard shows local modules, recent selections and source checks.
**Inspector** shows dependencies, customized files, runtime services,
hooks, filters and routes. **API client** dispatches guest requests to the
local application and shows response timing and SQL executed during request
handling. It does not forward a browser login. **Logs** filters the latest
200 KB of a selected local log. **Cache** lists up to 500 cache files and
links to the cache commands. **Commands** offers a fixed list of Laika and
test commands. Jobs run synchronously with a 180-second and 4 MB output limit.

## Export, install and undo

**Export group ZIP** in **Packages** includes nested modules and their
identities. Import through **Studio ZIP** in another checkout. Studio verifies
the archive, checks module IDs, versions and UUIDs, and previews the entire
group. The destination group must be absent. Review `modules.paths` after
installing. The same file and size limits apply to the whole group.

**Packages** exports supported module sources and a manifest to ZIP. Review
the list before sharing. Binary assets, links, unsupported paths and larger
files are excluded. The limit is 350 sources and 6 MB. **Duplicate** copies
and renames common module identifiers. Review custom route names, tables,
roles and references in the preview.

Only install packages from trusted authors. Checksums detect changed files
but cannot establish who created the package. Studio checks the PHP version,
literal required-module declarations and package versions. Upgrades keep
extra local files and refuse to replace existing migrations. Inspect every
changed file before installing executable code.

Use the change ID in **Packages** to preview undo. Studio checks that the files
still match the applied versions. Undo restores source files only. Roll back
database changes separately before removing migration files.

## Upgrade and recovery

1. Start from a clean branch and back up the development database. Keep
   `config/database.php`, local environment files and `system/Backups/`
   private. Stop the running Studio process.
2. Update the checkout and run `composer install` including development
   dependencies. Studio uses `nikic/php-parser` for structured source edits,
   `ext-zip` for packages and PDO for the selected database. The committed
   editor bundle works without Node. Keep existing identity files and
   qualified markers. Legacy modules need no bulk conversion.
3. Clear stale caches with `php laika cache:clear` on the development copy.
   Check `php laika module:list`, `php laika route:list`,
   `php laika migrate:status` and `php laika migrate --pretend` before
   deciding whether to run migrations. Restart Studio with a fresh link.
4. Review the Git diff and run the checks below. Test application-specific
   handlers, data bindings and access rules before deploying.

**Backups** lists the latest 50 source changes for the selected module.
**Restore now** restores an unchanged set of previously existing files and
makes a recovery backup. Changes that would delete a file require a preview.
If a file changed again, use **History** in its editor to compare the earlier
version. **Review reverse move** starts a new refactor using an earlier
path and ID. It preserves subsequent edits. It does not replay the old backup.

If an upgrade or rename was interrupted, stop other writers. Compare
`system/Backups/studio/rename-…/restore.json` with the checkout and the
default migration table. Restore the original folder and affected sources
from the recorded before-images or the matching Git revision. Restore the
corresponding database backup if history changed. Clear caches and repeat the
module, route and migration checks. Never run a migration again solely because
a renamed ID appears pending.

## Development checks

From the project root, run the Studio PHP tests and the Chromium smoke test.
The latter uses Playwright from `tools/editor/node_modules` and a temporary
project with its own SQLite database.

```sh
vendor/bin/phpunit tools/studio/StudioTest.php
php tools/studio/database-test.php
npm ci --prefix tools/editor
tools/editor/node_modules/.bin/playwright install chromium
node tools/studio/browser-test.mjs
```

The database check uses in-memory SQLite by default. To run against an
isolated MySQL or PostgreSQL test database, set `STUDIO_TEST_DSN`,
`STUDIO_TEST_USER` and `STUDIO_TEST_PASSWORD`. It creates and drops test
tables. CI uses disposable services. Never point it at a production database.

To rebuild the local editor and its license notices, run the following.

```sh
npm ci --prefix tools/studio
npm run build --prefix tools/studio
```
