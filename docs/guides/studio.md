# LPHP Studio

Studio is a local module builder, editor and development console. It runs
without booting application modules, so you can edit a module with a PHP error. Generated modules run without Studio.

## Version history and compatibility

Studio **1.0.0-rc.1** targets LPHP 3.2.7, PHP 8.2–8.5 and builder
schema 2. Use the Studio ZIP from the matching framework release. The
manifest records both versions and a hash for each shipped file.

This release candidate includes the visual module and template builders, grouped module
management, workflow simulation, role editing, dependency analysis and
generated asset upgrades. Earlier format 2 module blueprints retain their
custom source. Review changes in a disposable checkout before upgrading.
Older generated assets without hashes stay untouched.

## Start in a trusted development checkout

A Git checkout includes Studio. For a release installation, download the
matching `-studio-dev.zip` and its checksum, verify with `sha256sum -c`
on the checksum file, then extract the ZIP into your development project
root. Studio lives under `tools/studio/`. The application archive excludes it.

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

## Choose how to work

Choose **Beginner** in the top bar for a shorter tool list and guided module
creation. Open **Visual builder**, choose a starter, then use **Next** to
configure the fields, try the preview, add workflows and review a summary.
Select **Review files** to inspect the diff. Fix highlighted inputs before
applying. **Advanced** restores the full tool list. **Guided steps** and
**Show all steps** switch the current form without clearing edits.

Focus a control to see guidance. Open **Project field library** to save a
standalone field definition, then insert a copy on another form. Copies
receive unique keys. Related fields, nested rows and formulas rely on other
columns and must be configured on the destination form.

**Undo** and **Redo** work in the current visual editor. In **Drafts and
presets**, use **Undo across builders** to return to a previous module or
template edit. The current browser session retains up to 40 draft changes.
Rapid edits may be grouped. The saved revision must still match. Use
**Backups** for files already applied to disk.

## Editor, Git and recovery

Open two files and choose **Split editor** or press **Ctrl + \\** to put
the last other tab beside the active file. Select the filename over the
second pane to switch sides. **Save layout** and **Restore layout** remember
file paths and the split in this browser. Save edits separately. Export
snippets to reuse them in another checkout.

PHP syntax diagnostics run against the current buffer using the PHP
version serving Studio. Use **Ctrl + Space** for completion, **F12** for
definitions and **Shift + F12** for matching identifiers across module
files on disk. The reference list excludes strings and comments and stops
at 500 lines. Textually identical identifiers can refer to different symbols.

**Preview rename** handles a named class in its own file or direct
references to a private instance method or property. Class changes use
the PHP parser to resolve imports. The default scope is the current module.
For a class, choose **Update PHP references in all discovered modules**
to review one change across module directories. **Versions → Project class
renames** provides a reviewed reversal if the affected files still match.
Completion after `$this->` suggests members declared in the current buffer.
Check files outside the selected scope, aliases, dynamic accesses and
generated blueprints separately. Save open edits first and review the diff
before applying. Run the module tests after the change.

Use **Git** to preview staging or unstaging individual source files.
Refresh after external changes. **Commands** keeps the last ten results in
memory until reload. Clear results before sharing your screen. Cancellation
requests termination of the direct PHP process. Child processes and writes
already made can remain. Inspect migration status before retrying a migration.

In **Versions**, capture a named snapshot before a large edit. Use
**Choose files** to restore a subset. Studio includes the matching saved
visual blueprint and compiled template together. Partial restores leave
new files in place. Open **Automatic revisions and file comparisons** for
file history and reviewed backup restores in a module or project templates.

## Test a visual application

Launch **Start guided build** in the dashboard walkthrough. In **Application
builder**, choose a starter, add custom fields and set the parent record
and display column for each link. Use **Test application** to try adding
a parent before a child. Switch to Reader to check the read-only view.
Reopen the sandbox after changing the specification.
Verify route access, permissions, workflow
effects and database constraints in a disposable application as well.
**Export specification** saves the generation inputs. **Review application**
shows the module group, migrations and selected roles, reports and overview.

In a conditional save rule, drag the summary to change priority or use the
move controls. The first condition group and its optional alternative
each support all or any. Either group can trigger the assignment.
Choose an otherwise value or enter a rejection message to stop the save
with HTTP 422 if both groups fail. Use the workflow debugger to inspect
the decision. The route form's **Request lifecycle** panel simulates
sign-in, a capability and rate limiting using the current route metadata.
Use the API client to test the application's actual access checks.

### Exercise a linked application

Choose **Billing starter**, then **Test application**. Turn on **Validate
writes in SQLite** and add a customer and an invoice for that customer.
**Check test database** builds the tables from the migration plans, loads
your sample rows and checks foreign keys in an in-memory transaction.
Studio rolls the transaction back on success and discards the connection
on failure. The next check starts empty. Change the sample and retry if
the database rejects it. Use up to 250 rows and 100 fields per module.
The preview keeps rows in the browser and transmits them to the local
Studio server when checking them. Use synthetic data.

In **Database**, choose a table and expand **Compare schemas and connect
tables** to see its columns and neighbors. Select an adjacent table to
inspect it. **Compare module schema** compares the selected table with
the selected module's blueprint. Select the missing nullable columns
you want, preview the SQL for the current driver and review the migration.
Check the rollback carefully. Dropping those columns loses their data.

### Exercise nested decisions

In a create, update or save rule, expand **Nested steps and loops**.
Choose **Add on match** or **Add on failure**. For example, after changing
an order to Pending, set a review flag when the region is North. Add a
child step to check a second field only after that flag is set. A rejection
message stops the save on mismatch. Choose either a rejection message or
a failure branch for the same condition.

Studio runs the selected branch in order and repeats it until the values
stop changing or the pass limit is reached. Each root rule accepts up to
40 child steps, four levels and 1–10 passes. The loop covers field
assignments. Notifications and other post-save actions stay on the root
rule. Simulate both outcomes in the workflow debugger. A regression case
can assert a rejection instead of field values.

```json
[
    {"input":{"region":"North"},"expected":{"review":"1"}},
    {"input":{"region":"Other"},"reject":"Choose a supported region"}
]
```

Adapt the field names, conditions and exact error message to your rules.

### Generate and review test scenarios

In **Test studio**, open **Generate from routes and forms** and choose
a module. **Inspect test routes** lists GET routes without sending any
requests. **Use guest check** suggests a path, fills placeholders with
`1` and assumes a standard HTTP 200 or 401 response. Edit the expectation
for redirects, unavailable records and application-specific responses.
Use a disposable checkout before running guest requests.

**Draft form test** fills supported fields with sample values and adds
the Create action. **Draft workflow test** uses the first declared action
button and its expected value. Check the fixture records, sign-in state,
labels and success assertions before running the exported Playwright
test. The local guest runner accepts GET cases and response assertions.

## Template providers, shared layers and invoices

When generating a page controller, load providers and select **Model
columns** to match declared instance properties in a module's Model
directory with columns in the connected database. Choose an existing
capability and up to 16 fields. Studio compiles a query for the current
database driver. The signed-in page exposes 25 rows per page and supplies
rows, record, count and page to the template. The query reads the table
directly. Use a scoped application provider when records need tenant,
ownership, soft-delete or other row filters.

In **Design tokens**, set the surface, brand and text colors. The contrast
readout flags ratios under 4.5 to 1 for small text. Check the rendered
page too, especially over images. Save a named project token set and load
it in another template. Apply the Brand or Outline variant to a layer.
**Shared sections and logic** can insert a saved section inside an
unlocked container while preserving the existing children.

Save a linked component or Require layer before using **Review linked
designs**. Choose a module or the project templates directory. Studio
previews changes to properties, slots, variants and style on matching
unlocked instances in saved designs. Locked parents protect their
descendants. Resolve handwritten source differences before synchronizing.
Layer animations support load, hover, focus within and press triggers,
three speeds and the visitor's reduced motion preference.

In **Documents**, select **Invoice** to enter sample items, quantities,
prices and a tax percentage. Studio rounds each line and the tax to two
decimal places. Review the sample JSON and preview before exporting HTML
or PDF. The saved PHP or Twig view expects the application to supply
validated rows, subtotal, tax and total. Only the layout goes into the
design draft.

## Design and verify a records application

1. In the template builder, expand **Page sections**. Click a preset or drag it to a layer.
   Sections, rows, columns, heroes and feature cards expand into ordinary containers
   with editable children. Grid columns wrap as the available width changes.
2. Under **Page styles → Design tokens**, set surface and text colors, inset, corners and type sizes.
   Choose **Design variant** on a layer. Save a theme for reuse or choose **Review
   project palette** to publish shared values. A linked page reads its published
   palette. Unlink it to preview local token changes.
3. Under **Visual builder → Record pages**, enable separate pages. Select a page,
   assign its template and arrange fields by dragging them or using the left and
   right arrows. Selecting the dashboard enables it. Its counts cover the current
   page of filtered records. Zero and false both count as filled values.
4. Under **Integrations**, map a records module to an authenticated GET, POST
   or PUT endpoint. An optional **Success envelope** wraps successful results
   under one JSON key and appears in the OpenAPI download. **Test mapping offline**
   projects sample JSON with simulated access. It skips record validation, real
   authorization and database execution. Review the route before using the API client.
5. Expand **Arrange workflow** on a rule. Drag nodes or move them with the
   arrow keys. Click a node to edit its settings. Positions are saved in the
   blueprint. Earlier and Later determine execution order. Configure effects
   under **After a matching save**. The queue delay applies to email.
6. Set operation permissions under **API and permissions**. An optional page role
   adds a check to the HTML screen and hides its navigation link. **Preview with
   role** checks a single role name. Record access, downloads, JSON and writes
   still depend on the route and field policies. Test those separately.
7. Choose **Preview SQL** on a draft records module or migration. Switch between
   SQLite, MySQL, PostgreSQL and SQL Server to inspect generated apply and rollback
   statements. This uses the framework grammar with portable string quoting.
   The preview cannot detect live schema conflicts, server versions or data loss
   from rollback. Review pending SQL against a disposable database.
8. Under **Commands → Command line**, type a listed Laika command, use Tab to
   complete a unique prefix, then press Enter. Arrow keys recall commands for
   the current panel. Writes still require confirmation. **Recent requests**
   replays a guest GET with its original debug setting. Under **Search**, scope
   a replacement, inspect the affected paths and select files before reviewing
   each module or the shared template directory. The exported manifest lists
   all matches from that scan, including files you deselected.

### Generate a linked application

In **Application builder**, choose the folder and PHP or Twig. Open
**Application wizard** and choose two screen starters. For example, name
the primary Contacts module Customers and the related Orders module Orders.
Choose the text field that the relationship replaces and the customer
field to display. **Build linked screens** replaces the current group
draft after confirmation. Check the generated link in **Application map**.
Review the CRUD screens, editor and reader permissions, reports and
overview navigation together. Applying the group creates files. Run the
reviewed migrations and assign roles separately.

### Build a linked service desk

1. In **Application builder**, choose **Service desk starter**. This replaces
   the current draft after confirmation. **Application map** shows Clients,
   Tickets and Appointments. Both child modules use a required `client_id`.
   Select a card to inspect its link, then choose **Review application**.
2. In **Visual builder → State transitions**, choose a choice field,
   checkbox or toggle. Select two states or drag the current state onto
   the destination. Enter an action caption and an optional additional
   role. **Add transition** creates an editable conditional action. Try
   it on the sample form before generating the module. The saved action
   requires update access and any assigned role.
3. After migration, **Relationships → Connect tables** lets you filter
   the database and select both ends of another relationship. Choose
   the parent first, then the related table, or drag one onto the other.
   Review the proposed table, columns and migration before applying it.
4. Under **Integrations → Endpoint access and validation**, check the
   mapped names, required inputs and record permission. **Required
   endpoint role** adds a role check to the generated PHP handler.
   Try both outcomes with **Simulated endpoint role** in the offline
   tester. The OpenAPI export includes `x-lphp-permission` and any
   additional `x-lphp-role`. Assign roles separately in the application.

## Edit application configuration

Open **Settings → Config manager** to select a file under `config/`
or create one with an empty return array. Enter a path like
`billing/prices.php` to create folders up to six levels deep. The framework
uses `billing/prices` as the configuration namespace. Studio reads PHP syntax
using the development dependency `nikic/php-parser` without running the
file. For example, add an array named `reports`, then add a boolean named
`enabled` inside it. Removing a list item renumbers later items.

Expand a group to see its children. Use **Edit** for a named scalar or
**•••** for group actions, including rename, duplicate, move and delete.
Use **Queue value** to stage literal edits, switch files and choose
**Review batch**. One review can include up to 25 files with 50 changes
per file. Choose one PHP branch per file. The queue lasts until you
apply it, discard it, reload or leave Config manager. Review each file
and key before applying.

**History** lists local Studio saves with UTC timestamps, operations
and affected paths. **Review rollback** restores the complete previous
contents for existing PHP files in a save, including masked values.
Studio checks current revisions and backup hashes first. If a file has
changed, compare it in the individual file history. File creation,
schema writes and environment changes are recorded for manual recovery.

Studio serializes its own settings writes and checks every file before
replacing it. If a later write fails, it tries to restore earlier files
without overwriting external changes. A process interruption may leave
a partial save. Check any pending journals in
`system/Backups/studio-history/` and the corresponding private backups.
Avoid concurrent writers. The journal records paths and checksums.
Backups contain the original unmasked contents.

#### Visual settings

Use **Visual settings** to create or update a configuration file. Choose
a section, enter the values you want to change and review the resulting
keys. Empty inputs preserve current values. Use the tree for clearing
a value, changing an environment binding or selecting a conditional branch.

| Section | File | Examples |
| --- | --- | --- |
| Application | `app.php` | Name, environment, time zone, debug and resource limits |
| Mail | `mail.php` | Transport, sender, SMTP host, port and credentials |
| Cache | `cache.php` | Store, namespace, lifetime and database table |
| Session | `session.php` | Store, timeouts and database connection |
| Filesystem | `storage.php` | Default disk, local directory and S3 settings |

#### Protected settings and environment variables

Choose **Replace** to overwrite a masked string without displaying its
previous value. A replacement writes a PHP string to disk. To keep a
secret outside the PHP file, use the environment manager to set the
variable in `.env`, then choose **Bind** on the setting. Choose a variable
and a string, integer, boolean or list reader. Binding replaces the
previous PHP value or expression. Verify the variable is available in
each deployment. The two files are saved separately.

Enable **Use fallback** to supply a string, integer, boolean or
comma-separated list of strings when the environment variable is missing
or empty. Studio writes the fallback directly into PHP. Keep secrets out
of these defaults. Existing defaults stay masked. Enter a replacement
when rebinding or disable the option to remove the default.

Studio masks common sensitive names and some credential patterns.
Unusual names can escape detection and ordinary keys can be hidden.
Treat exports, backups and the checkout as private.

**Profiles** manages `.env.local`, `.env.testing`, `.env.staging` and
`.env.production` on the current machine. **Initialize** creates a file
with only `APP_ENV`. **Copy .env** saves the entire current file into the
chosen profile, including any secrets and the existing `APP_ENV` value.
Use **Edit** to customize the profile and **Check** to inspect dependencies.
**Activate** replaces the complete local `.env` after a masked review.
It does not deploy to a remote machine. The previous contents are backed
up under `system/Backups/studio-env/`. Check your project's Git exclusions
before creating profiles. System environment variables take precedence and
the framework can load `.env.testing` directly when running tests.

#### Database connections

Open `database.php` and choose **Database connections**. Create a named
connection or select an existing one. Enter the new address for MySQL,
PostgreSQL or SQL Server, or a file path or `:memory:` for SQLite.
Existing addresses are masked. Blank credential fields retain existing
credentials. Review the connection and optional default selection as
one change. Saving does not connect to a server.

To test, select a saved connection and choose **Test saved connection**.
Check the destination in your trusted checkout before confirming. Studio
uses the stored literal credentials and ignores unsaved fields. The dialog
lists installed PDO drivers. Network tests use builder-compatible DSNs
and issue `SELECT 1`. SQLite accepts an in-memory database or an existing
file inside the project, opened read-only to read the schema version.
Computed connections and environment-bound credentials require testing
through your application. The CI database job runs
`php tools/studio/tests/config-probe.php mysql pgsql sqlsrv` against
disposable services using the job's existing `DB_TEST_*` variables.

#### PHP source and validation

Expand **Source, schema and transfer**. **PHP source** edits the returned
array. For a ternary or a simple if/else returning two arrays, select
**PHP branch** to edit one side while preserving the other and the condition.
Studio also recognizes an array assigned immediately before returning that
variable and literal final overrides in `array_merge`, `array_replace` and
`array_replace_recursive`. The tree shows the editable array only. Inherited
values and arbitrary control flow are outside this view. Leave the markers for
hidden values and comments in place. Use **Expression** on a computed
value to supply a replacement PHP expression. Studio parses the source
without evaluating it. Only apply trusted PHP because the application
will execute it when loading configuration.

**Generate schema** proposes required types for named literals.
Use **Edit schema** to refine the sibling file, such as
`billing/prices.schema.json`. Start typing a setting path to see
completions. Studio infers the type, suggests bounds for integer ports
and offers values for common driver and environment settings. Adjust
the limits, choices, help and required flag, then choose **Update rule**
and **Review schema**. You can also edit the JSON directly.

```json
{
    "reports.enabled": { "type": "boolean" },
    "limit": { "type": "integer", "min": 1, "max": 500 },
    "currency": { "type": "string", "required": false, "choices": ["EUR", "USD"] }
}
```

Use dotted paths for nested keys. Choices compare against the displayed
scalar string. Studio checks the resulting configuration before applying
edits or restores. The application does not enforce these schemas at runtime.

#### Configuration health and guided renaming

Open **Health** to inspect schema problems, production debug settings,
cache freshness, installed PDO drivers and references across configuration
files. The dependency map checks literal names in common environment
and configuration lookups, including `getenv`, `Env::string`, `$_ENV`,
`config` and `$settings->get`. The scan covers up to 10 MB. Missing or
empty variables refer to the selected local file. PHP defaults and system
variables can still supply values. Dynamic names and runtime conditions
require manual review.

Choose **Dependency graph** to explore links between configuration
files and environment variables. Focus a node, search for a setting
and use **Open** to inspect its destination. Environment readers with
a default are distinguished from missing settings.

Health also reports repeated literal array keys with line numbers.
**Possibly unused settings** lists up to 500 candidates without a
recognized literal reference. The project scan checks up to 5,000 PHP
and Twig files or 30 MB and skips files over 500 KB. Check dynamic
callers, framework conventions and module defaults before removing anything.

When renaming a key or group, review the affected files. After saving,
choose a caller to review and update its matching configuration lookups,
including descendants. Changes apply to one PHP file per review and
include matching calls in both branches. Reopen **Health** to update any
remaining references. Check schema rules and application code separately.

#### Comparison, transfer and recovery

**Snapshots** saves the project's configuration PHP files privately under
`system/Backups/studio-snapshots/` with per-file checksums. Snapshots
contain unmasked source. Keep the backup directory private. Select a
snapshot and file to restore it in full, including a deleted file, or
choose individual literal settings in a direct return array. Selective
recovery merges the chosen entries and preserves unrelated changes.
Schemas and environment files have separate lifecycles.

For a different project, choose **Transfer → Export project**. Inspect the
JSON before sharing it. This export includes visible literal settings in
direct return arrays and skips protected values, expressions and unsupported
files. In the destination, open **Transfer** and select the JSON bundle.
Choose **Create** or **Merge** for each file and review its changes.
Reconfigure secrets and environment bindings locally. Imports support
up to 250 new keys per file in one review.

Use **Compare files** to compare settings by path. **Export JSON** skips
protected values and expressions. **Import JSON** merges a Studio export
into the selected file and preserves unlisted settings. Review the diff
before writing.

**Find usages** searches for quoted references in PHP and Twig files
under `modules`, `templates`, `app`, `routes` and `engine`. Review
possible callers when changing a type or removing a path. The scan skips
files over 500 KB and stops at 5,000 files, 30 MB or 100 matches.
Dynamic references may be missed. Update callers separately.

If the file changes after review, reload and review again. Studio saves
the original file under `system/Backups/studio-config/` before replacing it.
Select **Configuration history → Compare and restore** to see the literal
changes. Restoring replaces the entire file, including hidden values,
comments and PHP expressions omitted from the diff. Verify the original
backup on disk first. **Clear config cache** removes only the generated
`system/Cache/config.php` file when present. Studio flags a cache older
than a configuration file or `.env` using file timestamps. Clear it after
editing and use `php laika config:cache` to rebuild it if needed.

### Compare local environments

Open **Settings → Environment manager** and compare `.env` with the
read-only `.env.example` or an existing local variant. Missing, empty
and different values are reported without returning stored values to the
browser. Use **New variable**, **Replace** or **Remove variable** to review
a single-line edit. Replacing a line removes its inline comment.
Studio creates `.env` on the first write if absent. Backups under
`system/Backups/studio-env/` contain the original plaintext. Check that
private environment files and backups are excluded from version control.
Selecting a file does not activate it. The framework normally reads `.env`
and uses `.env.testing` under test. System variables take precedence.

## Manage an application

Choose **Application builder → Billing starter** for a draft with Customers,
Invoices, Payments and an Overview page. Invoices require a customer and
payments require an invoice. The generated migrations create foreign keys
for `customer_id` and `invoice_id`. After installing the group, enable its
discovery in `config/modules.php` and run `php laika migrate`.

- For other groups, choose **Requires earlier module** to set load order.
  Use **Replace text with related record** to turn a text field into a
  required selector. Choose a display column from the parent screen and an
  unused foreign key name ending in `_id`. Save the blueprint to reuse these choices.
- Assign the generated reader or editor roles to accounts in your app.
  Staff also need access to the parent records shown in a selector. For
  example, an invoice editor needs access to Customers as well as
  `billing_invoices.editor`. Review the generated roles before applying.
- The starter enables reports and exports. The PHP navigation page at
  `/billing/overview` requires `billing_customers.editor` by default. Clear
  **Overview access role** to omit the page. Each linked screen checks its own permissions.

Recording a payment does not charge a customer, update invoice balances
or send reminders. Add those workflows separately.

An **Extensions** starter or a configured assistant can supply an application
draft. Use schema version 2, type `application`, a group `title` and one to ten
items. Each item uses a screen starter as its type, a PascalCase module label
and optionally the label of an earlier dependency. For example,

```json
{
  "version": 2,
  "type": "application",
  "title": "Sales",
  "items": [
    {"type": "Contacts", "label": "Customers"},
    {"type": "Orders", "label": "Orders", "requires": "Customers"}
  ]
}
```

The application builder opens the suggestion for editing. Generating files
still requires the normal review and apply steps.

For a custom project panel, download the panel example in **Extensions**.
Place the JSON file in `tools/studio-extensions/`. A version 2 panel has
`type` set to `panel`, a unique title and up to 30 items. Each item needs
a label and a type of `note`, `check` or `tool`. Tool items also need a
`target` matching a Studio tool name such as `Release preparation`.
Checkmarks persist in this browser by project, panel title and label.
Panels open existing tools and contain no executable plugin code.

**Projects** groups modules by folder, including nested folders such as
`Billing/Sales`. Choose a group to package its modules, or open an individual
module in its source or visual editor. The offline walkthroughs link to
the screens for building an order module, publishing a dashboard and
installing a package. To install, open **Packages**, choose a trusted Studio
ZIP and review the generated source changes. Configure discovery for the
target folder, inspect the dependencies, review pending SQL and run release
checks. A ZIP contains source files. Database contents and environment
settings stay separate.

**Versions** captures the supported UTF-8 source files in one application
group, module or shared template folder. The 50 most recent snapshots per
selection are available under the project's local Studio drafts. Keep each
snapshot under 500 KB. Compare against disk before restoring. Files added
later remain unless you explicitly select removal. Studio requires matching
module membership and preserves module identity files and migrations.
Use separate database backups. A restore itself creates a normal Studio
change backup.

**Projects → Start from existing PHP** infers fields from one class with
typed public properties, including promoted constructor arguments. Select
the file and review the inferred fields. The result opens as a new draft.
Private state, methods, custom validation, untyped properties, unions and
relationships need your review. Import a database table instead when the
schema is the best description of the model.

### Edit published application pages

Open **Application pages → Edit published page** and choose the installed
module. Studio reads the literal PAGE array from `Http/Portal.php` without
executing it. The saved widgets, calculation steps, bindings, account paths
and navigation are independent of subsequent dashboard changes. Change the
title or add pinned queries and review the update. The module ID and UUID
stay unchanged. Change both the module path and route to create a copy.

Studio compares the four generated files with `portal.json` before updating.
Original beta pages are recognized from their generator signatures. If a
file has custom edits, Studio preserves it and blocks regeneration. Create a
copy and merge your changes manually. Arbitrary PHP cannot be round-tripped
through the visual editor. Reopen a page if its revision changed on disk.

Widgets can bind **Current user ID** and **Identity tenant_id** to columns
of the base table. The generated handler gets both values from the
authenticated identity and combines the conditions with AND before
aggregation. A missing required tenant attribute denies the request.
Choose these bindings separately for each widget that needs isolation.
An unbound widget remains shared by everyone with the dashboard role.
Check joins and application-specific policies separately.

Bind **Exact URL filter** to handle `?filter=Open` or **Record URL key**
to handle `/overview/record/42` for a page at `/overview`. Widgets with
missing filter or detail inputs stay hidden. Pagination uses `?page=2`
and the saved query limit. Simulation accepts explicit example values
and reads local data. It does not establish a signed-in browser session.

### Preview the application

Open **Application pages** and choose **Application viewport** for a
390, 768 or 1200 pixel frame. **Preview guest** opens the account screen.
**Preview member** selects the configured dashboard role and runs the
selected queries. Change the simulated role to check the denied state.
Set the sample display name, owner and tenant when testing identity
bindings. **Preview account** uses the current sample identity.

The frame uses the generated page shell and Studio template metadata.
Forms stay inactive. To follow a configured link, use its **Inspect**
button and review the path before sending a guest request. Preview does
not sign anyone in, execute custom template PHP or send forms.

### Workspace controls

- Press **Tab** at page load and choose **Skip to workspace** to move past
  navigation. In the command palette, use **Up** and **Down** to move between
  search and results, **Enter** to open a result and **Escape** to dismiss it.

- Use the sidebar button beside search to collapse or restore navigation.
  **Settings** offers Indigo, Ocean, Forest and Plum accents, plus Comfortable
  and Compact spacing. Studio remembers these choices, collapsed tool groups
  and sidebar width in this browser. These preferences affect Studio only.
- Select **Studio** in the breadcrumb to return to the dashboard. Related
  tools appear beside **Pin tab**.
- In a results table, select a column heading to sort, then select it again
  to reverse the order. **Columns** changes which fields appear. On longer
  tables, **Results per page** and the arrow buttons control paging through
  the loaded results. The header checkbox selects the current page. Selections
  carry across pages. Filtering drops selections outside the matches.
  **Copy selected** and **Export selected** use JSON with visible text columns
  and omit interactive cells. The Permissions matrix uses its checkboxes
  for grants.
- Under **New module**, choose **Guided setup** to work through the steps
  for your preset. Enable CRUD to configure fields. Use a bigInteger field
  with a referenced table for a relationship. **Generation plan** shows
  selected components, dependencies and relationships. **Preview files**
  opens the file changes for review before writing. **Show all sections**
  keeps your inputs and returns to the complete form.
- In **Templates**, open **Linked components** under Insert to search project
  and module views. Choose a result to insert a reference. The selected
  layer toolbar can open its editable source. Drag the panel dividers or
  focus them and use the arrow keys. Double-click a divider to reset its
  width. The canvas shows its width before zoom. In **Full preview**, enter
  a width from 240 to 2560 pixels or choose a device preset.

- Use **Ctrl + K** to find tools and files. Collapse tool categories or use the sidebar width
  slider. Right-click a tool to pin it or assign an Alt + Shift + letter
  shortcut. **Studio workspace** lists shortcuts and the cross-builder
  undo and redo history.
- **Pin tab** keeps up to eight panels in memory. Drag tabs to reorder
  them. Closing the browser discards pinned panels. Review source revisions
  when returning to a draft after an external change.
- Visual module and template editors retain their local draft histories.
  Module creation, application groups, application pages, queries, scheduled
  transitions, documents and test plans also offer **Recover draft** after
  edits in the same browser session. **Draft revisions** keeps up to ten
  snapshots per draft in this tab, grouping rapid edits. **Restore revision**
  replaces the draft after confirmation. Application groups, pages, queries,
  scheduled transitions, documents and test plans also participate in
  **Undo across builders** and **Redo across builders**. Source files and
  configuration have separate history. Recovery excludes document sample
  data and test input values. Use **Forget draft** on shared computers.
- In **Visual builder**, open **Connect workflow nodes**. Drag each node
  into its matching position or activate the button using the keyboard.
  Set a trigger, condition, target and optional alternate result. Append
  the rule to the ordered workflow and test it against sample fields.
  Use field settings for required conditions, ranges and dependent choices.
- In **Relationships**, select two tables and expand **Trace relationship
  path**. The diagram follows the shortest existing chain in either direction.
  If the tables are disconnected, it shows the two endpoints. Drag a column
  onto an ID or select the endpoints and delete behavior. Review the migration
  on MySQL or PostgreSQL. SQLite needs a table rebuild for that change.
- **Relationships** creates migrations for pivot tables, self-referencing
  edge tables, nested child tables and polymorphic links. Editing the new
  table name updates the diagram. Focus or hover over a field to trace
  its connections. A polymorphic
  link stores a type and target ID. Validate the permitted types and target
  records in your application. The designer does not generate an ORM.
- In **Database**, compare a records blueprint against its table.
  For a database-only column, type the exact `table.column` to review a
  permanent drop. Studio generates a forward-only migration. Back up the
  database and check indexes and dependencies before running it.

### Design library and integrations

**Design library** builds a reusable layout with a property, named slot,
style variant and optional event button. Insert it through **Component**
in Templates, map the property and choose a template for the slot.
The event button exposes `data-studio-event` for a click listener supplied
by your application. HTML import converts a limited set of headings,
paragraphs, sections, local links and images to editable layers. It drops
scripts, styles and unsupported behavior. Review the result before saving.

In **Templates**, filter blocks, adjust the layers panel width and save
a named theme with fonts, colors, spacing and breakpoints. Applying a
saved theme copies its settings. To synchronize multiple pages, publish
the project palette with a theme mode and link it under Page styles.
The linked stylesheet includes font, gap and dark colors. Breakpoints
remain part of each generated design.

**Documents → Download server PDF** uses Dompdf with remote resources
disabled and exports the sample preview on A4. Very complex CSS may differ
from browser printing. **Design library** also generates a PHP campaign
helper for a selected message template. Its queue method takes up to 100
opted-in recipients with `email` and optional `data` values, plus an
optional delay in seconds. Configure the application's mail transport,
queue and worker. Studio does not send the campaign.

For live JSON samples, set `STUDIO_REST_SOURCES` to a JSON object mapping
names to public HTTPS endpoints before starting Studio. For example,
`{"catalog":"https://example.org/catalog.json"}` defines a source named
`catalog`. **Integrations** asks before making a GET request. Redirects are
disabled and samples are limited to 500 KB. Avoid embedding credentials.
The exported adapter maps data supplied by your application.

The optional assistant in **Extensions** can append a selected records
module's table name, field types and relationships to the editable prompt.
Review the prompt before submitting it to your configured provider. Refine
or download its suggested blueprint before opening it in a builder.

## Build a sample application

1. Open **Application builder** and keep the Commerce example. Contacts is
   independent and Orders requires Contacts. Each starter gets a qualified
   ID, a table, CRUD screens and a boot test. Dependencies control load
   order. Add foreign keys separately.
2. Enter `manager,director` for Orders under **Approval roles in order**.
   Review the PHP or Twig output, then choose **Install group**. This only
   creates new groups. Verify your configured module paths include the new
   directory and preview migrations before applying them.
3. Assign the roles and the corresponding update capability in your
   application. Each approval advances the read-only approval field to the
   next stage. Rejection ends the chain. The same helper is available when
   creating a screen in **Visual builder**. Use conditional rules to branch
   on other fields.
4. In **Scheduled workflows**, select Orders and change an editable choice
   such as Draft to Pending on a UTC schedule. Each run updates at most
   500 matching rows in ID order and fires a per-record hook named
   `studio.<table>.<job>`. Schedule the worker and queue in your environment.
   These jobs write directly to the database and skip form effects. Protected
   approval columns cannot be batch targets.

   Open **Batch conditions** to narrow the collection. Add a group for each
   requirement and use **Add alternative** for interchangeable matches
   inside a group. All groups must match, with up to eight comparisons in
   each of eight groups. The job rechecks each row when updating it.
   A failed update rolls back the batch. Enable the retry option for up to
   two retries on transient transaction failures. Hooks run after the
   transaction returns. A hook failure cannot undo committed updates.

### Queries and live dashboards

Use **Query builder** against a development database. Select a base table,
select a **Join table**, then use **Add join** for up to four joins in total.
The left side can use any already connected table. Use **Keep unmatched**
to retain rows without a matching record. Each table may appear once.
Select grouping columns and an aggregate. For example,
group Orders by status and choose SUM of unit price multiplied by quantity.
Filters apply to input rows. **Minimum aggregate** filters totals after
grouping. Sort by the first column with **Label** or the final column with
**Value**. Run the query, inspect the SQL and download the results.
The preview limits output to 100 rows. Division by zero produces NULL.

Choose a table, KPI, bar chart or line chart and pin it to **Live dashboard**. The KPI uses
the last column of the first row. Bars use the first column for labels and
the magnitude of the last for lengths. Line charts plot the last numeric
column in query order. Use ascending label order for dates. Under **Widget
settings**, change the title, chart type or full-row placement. Reorder widgets by dragging or using
Earlier and Later. A dashboard holds 12 widgets. Refresh manually or every
minute. Studio stores query definitions and filter values in project
snapshots and reads fresh results from the default connection. Avoid
sensitive data. These tools operate in Studio with developer database access.

### Publish an application page

1. In **Query builder**, select the fields the audience should see, join a
   related table if needed, and pin the query. Repeat for each table, bar
   chart or KPI.
2. Open **Application pages** and choose an unused module path and URL,
   for example `Billing/Overview` and `/billing/summary`. Choose a role
   recognized by your application. Enter navigation links such as
   `Orders=/orders, Invoices=/invoices`.
3. Select **Publish widget** for each query to include. Each widget uses
   the saved filters, sort and limit. A custom PHP or Twig template can
   consume `rows`, `record` and `count`. Column names use underscores,
   for example `orders.total` becomes `orders_total`. Include any external
   templates and their modules when you deploy.
4. Add logic steps, drag the handles or use Earlier and Later. Each step
   runs on each returned row. Multiply `orders_total` by `1.2` into
   `gross`, then compare `gross` with `100` and assign a label in each
   branch. For text comparisons prefix the value with a double quote,
   for example `"Open`. Keep and Exclude filter the result after the SQL
   limit. A zero divisor or nonnumeric arithmetic input produces null.
   For a conditional calculation, choose an earlier field under **Run when**
   and enter **Equals text** without quotes. Other rows copy the left field.
   Arithmetic steps allow 1–36 **Iterations**. Each pass uses the previous
   result and the original second operand. Multiplying 3 by 2 three times
   produces 24. Reuse the output variable in subsequent steps.
   Limits are 12 widgets, 100 rows per widget and 24 steps per widget.
5. Try the required role and a different role in **Simulate dashboard**.
   The simulation reads local data. The preview table shows intermediate
   columns too. Review the generated module, apply and download its ZIP.
   The dashboard uses the database dialect and schema present at generation.
   It reads directly from the default connection. Widgets without identity bindings return the
   same results to everyone with the selected role. Review each widget's
   user and tenant bindings before deploying.
6. The generated `/billing/summary/account` page accepts local account
   endpoints. **Use LPHP Accounts routes** fills them from the
   [Accounts starter](starter-modules.md#accounts). Enable it, migrate and
   configure registration, signing and mail first. The starter returns JSON
   and handles identity, recovery and verification. Applications that need a
   custom redirect or two-factor journey should connect their own handlers.
   Blank endpoints hide those forms. The profile preset submits PATCH.
   Check the real application with a test user before distribution.

**Load journey simulator** reads an existing records blueprint and runtime
role grants. Supply initial field values as JSON and arrange view, create,
update and action steps with different roles. The trace shows changes to the
sample record. It does not execute validators, policies, side effects or
database writes. Use **Test studio** for browser scenarios against an
actual application.

### Design and reuse application assets

- In **Database**, select the matching module and table and choose
  **Compare module schema**. Review missing fields as an additive migration.
  The comparison preserves database-only columns and flags differences in
  type and nullability. It leaves relationships, indexes and defaults for separate
  migrations. Dropping a database-only column requires explicit confirmation. Review pending SQL before
  applying migrations.
- **Visual builder → Quotations** combines multiple steps, dependent
  offices, nested line items and a calculation of unit price times quantity.
  Pricing uses the separate pricing inputs. The list of items is descriptive.
- Save named application blueprints in **Application builder**. Loading
  restores the group, view engine, starters, dependencies and approval roles.
  Pick a new directory before generating another copy.
- **Templates** offers a custom pixel width, flex direction and wrapping,
  and **Split source** for comparing the design with generated PHP or Twig.
  **Workspace** shows the module graph and saved template usage.
- Use **Workspace** to drag editable module files or folders onto a
  destination or enter a new path. Review every move. Empty directories,
  binary assets, migrations and module metadata stay in place. Update PHP
  namespaces, paired design files and references as needed.
- In **Search**, find literal replacements across modules and shared
  templates. Review and apply each directory separately. Keep generated
  sources and their design metadata consistent. Use **Backups** to undo.
- The source editor keeps unsaved text in browser session storage per project
  and file. Reopen a file after reloading the tab to restore it if its disk
  hash still matches. Closing the browser can clear session storage.
- **Translations** lists missing keys per locale. **Media** filters the
  image collection and downloads an inventory of asset paths.

### Documents, integrations and operations

**Documents** builds email and report views. Choose blocks, sample JSON or
a pinned query, and preview. Download a sample HTML document or select
**Print or save PDF** in a browser with PDF support. Saving a project view
writes its PHP or Twig template and design metadata. The application supplies
runtime data and sends any mail. Review links and client compatibility before
sending. Preview exports include only the first 20 table rows.

**Integrations** maps JSON paths such as `customer.name` into flat output
keys. Paste a sample, preview and export the JavaScript adapter. This is a
local transformation. Supply your own API transport. **Operations** shows
queue and scheduler output on demand or every 30 seconds and links to failed
jobs. Profile repeatable local guest GET requests, compare median and p95
latency, SQL time and peak memory, and export the measurements. Each sample
runs in a separate application worker.

**Documentation** can download a combined Markdown reference for local
modules, routes, fields, rules and view dependencies. **Extensions** can
prepare a structured module prompt for the configured optional assistant.
Review the provider output in the visual builder before generating files.

### Shared styles and navigation

In **Templates**, enable **Alignment guides** to see the percentage ruler.
Use **Project symbols and styles** for reusable layer and page style presets.
These copy settings when inserted. Insert a linked partial to share future
content changes across designs.

To share a live color palette, set the background, text and accent colors,
then select **Review project palette**. Review the CSS in
`templates/assets/studio-palette.css`. Enable **Link project palette** under
**Page styles** on each design using it. The palette supplies background,
text, accent colors and published design tokens. Deploy the
shared stylesheet alongside linked templates.

Choose the Menu layer for a horizontal menu,
sidebar or breadcrumbs. An optional capability such as `orders.view` checks
the boolean entry of the same name in the controller-provided `permissions`
map. Missing entries hide restricted links. Enforce access on the route too.

### Tests and release preparation

In **Test studio**, select API to run a local guest GET and compare status
and response text. The preview uses the first 200 KB of the response.
For browser, form and workflow tests, arrange steps and download the
Playwright spec. Run with `@playwright/test`, a configured baseURL and
test identity in a disposable application. Submissions can change data.

**Release preparation** checks the local PHP environment, declared package
dependencies, source and application boot. Download the report and build a
module ZIP for installation through Packages. Provision dependencies, review
configuration and test migrations on the target separately. Studio never
publishes the ZIP.

## Choose PHP or Twig

New designs, template sets and HTML forms start with **Twig**. Open
**Settings → Default template engine** to choose PHP for new work. Studio
stores the preference in this browser for this origin. Existing designs
and blueprints keep their saved engine. Older layouts without an engine
setting open as PHP.

- **Templates → View engine** sets the format for a project or module
  design. To switch an existing design, open it, change the engine, then
  choose **Convert to PHP** or **Convert to Twig**. Use **Copy design**
  and another name to keep both versions.
- **Visual builder → Form engine** sets the format for the generated form
  and navigation. Reopen an existing module to convert both together.
  Existing custom field partials and linked summaries keep their own engine.
  Change a summary separately under **Templates**.
- **New module → Template engine** applies to standard and CRUD starters
  that include templates. You can also select an engine when adding a
  template component to a module.

Review the new file and removal of the old one before applying a conversion.
The extensionless render name stays the same. Studio checks for competing
files and customized source. Use **Backups** to restore the previous version.
Handwritten templates stay in their original language. For module Twig
files, the source editor highlights expressions, tags and comments.
**Check Twig** parses the buffer without executing it. Syntax checks also
run on save. Project filters and functions are allowed by name, so verify
their availability and output in your running application.

## Build a screen without writing PHP

Open **Visual builder** from the sidebar. Choose **Create new** or select
an existing Studio form under **Module to edit**. The same editor opens
from **Edit visually** in a module with a compatible blueprint.

1. Choose Contacts, Orders, Inventory, Support tickets, Appointments or Blank.
   Give the screen a title. For example, **Support tickets** in group
   `Service` creates `modules/Service/SupportTickets` with the address
   `/service-support-tickets`. Review the suggested table, address and
   editor role under **Names and access**.
2. Add fields by label and control type. Drag labels or use the arrows
   to reorder them. Select a field to change its label, section, list
   visibility, search or filtering. For a choice field, enter the options
   separated by commas. For an optional field, **Validation and visibility**
   can show it only when another field has a particular value. Try selecting
   Status and entering `Resolved` for the condition on a resolution note.
3. Pick sections, tabs or steps. Set the sorting and page size. The preview
   uses example data and supports trying the visibility rules.
   In steps mode, set **Show only when** and **Equals** on a field and
   choose **Apply visibility to step** to copy the condition across its section.
   Choose a field from an earlier step. Review changes to nullability before
   applying. Steps with no visible fields are skipped. Next validates the
   current step and the last visible step shows the save action.
4. Under **Template above the form**, select an existing view or choose
   **Create a summary from list fields**. The latter creates an editable
   `Templates/record_summary.twig` with up to twelve listed fields. Use
   **Customize summary** to adjust the columns and design later. At runtime
   the template receives the current page of filtered records as `rows`,
   the first row as `record`, the row count for this page as `count`
   and its number as `page`. List visibility controls presentation only.
5. **Review module** shows the planned files. Applying creates the form,
   handler, routes, access declarations, model, migration, test and blueprint.
   It does not run migrations or grant users a role. Check grouped module
   discovery, preview pending SQL and confirm database changes separately.
   The migration command covers all pending changes. Assign the displayed
   role through your application before visiting the page.

Visual updates preserve existing column names and types. New fields on an
existing table are nullable so existing rows remain valid. You can require
a value on future submissions. Changing or dropping a stored column requires
a separate migration. Studio stops before replacing a customized form when
the requested change would rewrite it. Keep the generated `builder.json`
with the module. Review changes before applying them.

### Layout, records and endpoints

- Pick **Page layout** to put the whole screen inside the `content` block of a
  saved Studio layout. **Template above the form** adds a separate view inside
  that block. The layout receives the form context. Use the inner template for
  bindings such as `record`, `count` and `page`.
- Set **Field width** to Full, Half or Third. Fields wrap on narrow screens.
  **Show records table** adds a table above the editable records. Drag fields
  to set their order. Use **Show in list** for visibility and **Table badge**
  for compact labels. Filters, sort order and pagination apply to the same rows.
- Inspect **Schema and relationships** before applying. For new fields choose
  an index under **Database index**. On a related record, unique enforces
  one-to-one and a normal index supports many records per target.
  **Many-to-many join table** creates a pivot migration on new modules. Run
  both parent migrations first. For another Studio records module, choose a
  **Join display field** and enable PUT to add Attach and Detach controls.
  Users need update access on this screen and read access on the target.
  Leaving the display field blank creates the migration alone.
- Under **API and permissions**, keep GET and select POST, PUT and DELETE as
  needed. HTML forms and JSON clients share these routes. Use the
  `Accept: application/json` request header for JSON. PUT and DELETE take an
  `id` query parameter. **Export OpenAPI** downloads a starting specification
  with the selected paths, form fields and capability names. Document any
  application-specific authentication and custom responses separately.
- On creation, **Separate capabilities** gives each enabled operation its
  own permission. A distinct **Reader role** grants only the view capability.
  Users still need assignment through the application. Endpoint changes on
  existing modules require the generated access and routes block to match.
- **Fill sample** populates the preview. Try phone and tablet widths or
  simulate empty, loading and error states. The default preview uses examples.

### Existing tables and separate pages

In **Database**, inspect the diagram, choose a table and select **Import into
visual builder**. Choose only the columns you want the endpoint to return.
Use a lowercase table name with an integer primary key named `id`. Studio
starts with GET and skips table creation. Before enabling writes, verify the
column types, generated IDs, defaults for omitted columns and timestamps.

In **Record pages**, enable **Separate record pages**. Choose a page to set
its heading, optional template and field order. Use **Move field to top** to
arrange fields independently for each page. The list is the default. Use
`?screen=create`, `?screen=detail&id=1` or `?screen=edit&id=1` for the other
screens. Available pages follow the enabled operations. The JSON endpoint
continues to return records. Hiding fields on a page affects HTML only.

**Load preview records** reads from the local database through Studio's
database explorer. Use **Use examples** to clear the sample. The preview
role simulates the form controls and does not sign in as that user.

### Dependent choices and nested fields

Add two **Choice** fields, enter comma-separated options and select the
second field. Under **Filter choices by**, choose the first field and map
each child option to a parent value. The browser filters the options and
the generated handler validates the pair. Use an independent parent field.
A **Nested rows** field stores up to 100 rows in a text column as JSON.
Define up to ten lowercase column names, for example `item, quantity`.
Each cell accepts scalar data up to 1,000 bytes. Use a related module when
rows need their own permissions, indexes or record IDs.

Use **Repeat values** for a flat list. **File** accepts PDF and plain text
alongside the image formats. **Rich text** uses the framework editor.

### Bulk and spreadsheet tools

Enable **Spreadsheet and bulk tools** in the visual builder. **Edit here**
opens the existing form in the table when using an inline screen with PUT.
Save and reload a filter in the current browser. Export selected rows or
the current page to CSV or Excel XML Spreadsheet 2003. The latter uses
`.xml` files. The export includes listed
columns and their full values. CSV prefixes formula-like values with an
apostrophe. Excel XML stores values as strings.

With POST enabled, **Import as new** accepts a matching header and ignores
the ID column. Include all required fields. File inputs require the form.
With DELETE enabled, select records before choosing **Delete selected**.
Each batch accepts up to 100 records and stops on the first failed request.
Successful rows remain saved. Check them before retrying.

Enable **Native XLSX and PDF** for downloads of listed columns on the
current page or a selection from that page. XLSX import requires POST, PHP
ZIP and SimpleXML. Use a workbook up to 1 MB with headers on the first row
of `sheet1.xml` and up to 100 records. Use literal values and enter dates as
text in the expected format. Formulas are rejected and Excel date serials
are left as numbers. Review the preview before importing.

### Arrange form steps

In **Visual builder**, select a field after the first field in a section.
Open **Form steps and dependencies**, enter a unique name and choose
**Split before selection**. The selected field starts the new step. Use
**Step up**, **Step down** and **Merge into previous** to change the
sequence. The list shows fields that control visibility, required values
or dependent choices. Studio checks that these inputs precede the fields
they control before applying a step change.

### Drafts and recovery

In the visual screen or template builder, expand **Drafts and presets →
Live editing**. Open the same design and revision in two local windows.
Choose distinct author names and join the same room. Studio polls for
updates and waits while you type. If drafts differ, download a copy before
choosing which one to keep. Studio does not merge simultaneous edits.
Review and apply the shared draft separately to change project files.

Other editors' pointers update on each poll. **Lock item** reserves a
one-based top-level layer or field position in the room. Other editors
can still change unrelated items. Use **Unlock** before reordering.
Locks expire after 30 seconds without an update. A lock only controls
shared draft updates. It cannot prevent a direct file edit.
Rooms keep 30 comments and five previous revisions. **Load room version**
replaces your draft and shares it on the next successful update.

Room data stays under `system/Backups/studio-live/` until the last editor
leaves explicitly. Closing a window unexpectedly can leave a file behind.
Use a snapshot for durable history and keep Studio on loopback.

**Project settings** sets the module group, template folder, form layout,
page size and accent for new designs in this checkout. **Share snapshot**
saves a named copy under `system/Backups/studio-drafts`. Anyone using the
same checkout can list the latest 50 snapshots for the same design and saved
revision. Loading a snapshot brings it into the editor for review. These
copies stay on disk independently of the browser's autosave history.

Under **Backups**, select a module or the project templates and choose a
timeline file. Compare a pre-change snapshot with another version or the
current source. Review the restore before applying. Visual template restores
require matching design metadata. Use a complete backup for engine changes,
module identity, migrations or blueprint changes. If a source file changes
on disk during editing, compare both copies and edit the merged text before
reviewing the save.


Both builders autosave design changes locally. Open **Drafts and presets**
and choose **Restore selected** to recover work. Studio groups rapid edits
and keeps up to eight draft snapshots per workspace, design and saved
revision. A new design shares the new-design draft list for its destination.
Save a named preset before starting another design. Presets keep up to 20
entries per builder in this browser. Editing an existing module has a
separate list to keep its schema intact.

The visual builders flush pending changes when the page is hidden.
If a storage warning appears, keep the editor open and review or export
the changes before leaving. Studio requests a browser warning for pending
source edits or failed draft writes. Browser settings can suppress it.

Browser storage belongs to a particular host and port. Keep the same Studio
address for recovery. Drafts may contain text, field defaults and role names.
Keep private data out of designs. Review and apply writes to project files.
Use **Backups** for changes that have already been applied.

### Relationships, calculated amounts and record rules

In **Calculated amount**, use **Add operation** to chain up to 12 more
steps. Each step uses the previous result and a number or numeric field.
For nullable editable fields, expand **Additional required conditions**
and choose whether any or all comparisons must match. The existing
required setting and **Required when** can still require the field
independently. Generated forms enforce the conditions on submission.

**Simulation history** retains the last ten completed simulations while
the builder is open. Download a trace or replay the inputs against the
current rules. Replay never sends mail or dispatches jobs. Enable **Log
matching workflow fields** before generating a screen to inspect matches
in **Workflow runs**. The log in `system/Logs/studio-rules.jsonl` records
record IDs and rule targets after a write, before effects run. A match
does not confirm that an effect succeeded.

Choose **Orders** to try a complete example. Enter a unit price and quantity
in the preview. **Try create** changes Draft to Pending. **Fulfill order**
then sets Fulfilled. These controls simulate field changes in the browser
without writing records or running application code.

**Execution order** connects each trigger, condition, assignment and effect.
Select a node to focus its form control. Drag a row or use **Earlier** and
**Later** to change which values the next rule sees. Run a preview action
to inspect the branch, before and after values and proposed effects. The
trace describes the preview and does not dispatch messages or jobs.

- **Related record** links a field to one record in another Studio form.
  Select its module and a listed field to display. On a new module Studio
  adds the dependency and foreign key. Migrate the related table first.
  On an existing table the new link uses application validation. Add a
  database constraint and module dependency separately if needed.
  Users need the related module's read permission to load labels and save
  links. The dropdown lists up to 500 active records. The stored value is
  the ID. Missing or soft-deleted targets cannot be selected on save.
- **Calculated amount** accepts a whole number or amount as the first input
  and another field or fixed number as the second. Choose add, subtract,
  multiply, divide or percent. For example, multiply quantity by unit price,
  then apply a fixed percentage to that result in another field. Calculations
  run in dependency order on create and update. Each step rounds to two
  decimal places, with ties away from zero. Missing inputs give an empty
  result. Cycles, division by zero and arithmetic overflow are rejected.
  Existing rows are recalculated on their next save.
- **Required when** matches another submitted field against a value.
  Set **Validation message** to explain how to correct a submission.
  **Write role** restricts changes to an optional editable field. Other
  users may still read the value. **Action role** checks a role in addition
  to the update permission when invoking that button. It leaves ordinary
  updates to the target field available.
- **Add workflow** runs a field assignment on create, update or every save.
  Choose **is** or **is not** for text, or **above** and **below** for numeric comparisons. Rules run in order after
  calculations. For a conditional save rule, choose **Add condition** to
  combine up to eight tests. **Match conditions** accepts **all** (AND)
  or **any** (OR). For example, require both a quantity below five and
  a price above two before changing a stock flag. The workflow diagram,
  form simulation, debugger and generated handler use the same grouping.
  Use **Otherwise set** for the alternate outcome. Later rules see earlier assignments. The target must be an
  editable, unconditional choice, checkbox or switch. Checkbox and Switch both store 1 for
  on and 0 for off. Change **Control type** between them without a migration.
- **Add action button** gives an existing record a named field change,
  optionally limited to a matching saved value. It uses the existing update
  permission and changes only its selected field and the update timestamp
  when enabled. It does not submit unsaved edits or run normal save workflows.
  These buttons are shortcuts for users who can already edit the target.
  Use application-specific authorization for approvals that require separate
  privileges.

### Events, mail and scheduled jobs

Use **Earlier** and **Later** to arrange rules. **Chain from result** inserts
a rule that tests the preceding assignment's field and value. It also matches
if that value was already present. Edit the new condition if needed.
Use a primary webhook and up to four additional HTTPS destinations, one per
line. Each destination gets a separate job and idempotency key. Webhook delay
can be set independently from email delay. For concurrent delivery, use
multiple workers consuming the same persistent queue. Delivery order is
unspecified. **Workflow runs** shows the worker command for the chosen
attempt limit and supports retrying failed jobs. The worker settings are
a command preview and do not start processes or change configuration.

Expand **After a matching
save** on a workflow to configure an LPHP event, inbox notification or
queued email. Effects run after the matching record is saved. An alternate
assignment does not dispatch them. An event named `approved` on `invoices`
dispatches `studio.invoices.approved` with the ID, field and assigned value.
Enable the Notifications module and migrate its table before using an
inbox recipient ID. Configure mail and the queue before enabling email.
The delay is in seconds, up to one week. Delivery failures after the write
can leave a saved record. Check the record before resubmitting.

In **Integrations → Scheduled record report**, choose a records module,
an optional equality filter, a job class ending in Report, a cron expression
and a time zone. Review the job and schedule registration together.
The job counts matching records, publishes `studio.<table>.<job>` and
optionally emails the count. The application must run the
[LPHP scheduler and queue](background-work.md). Saving the job does not
configure the host scheduler.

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
   apply the changes. Studio checks PHP, Twig and JSON syntax before writing.
7. Open **Commands**. Check `module:list`, `route:list`, `migrate:status`
   and `migrate --pretend`. Review the pending SQL. Running `migrate` applies
   **all pending migrations** on the default connection. Running
   `migrate:rollback` reverses the **entire last batch**. Use `db:seed` for
   one selected module. These operations require separate confirmation.
8. Under **Tests**, select the module and run `test:module`. Start the normal
   development application separately with `composer serve`. Open the generated
   route as a user with the appropriate [permissions](../reference/auth.md).

## Review and test changes

Open **Release preparation → Check entire project** to inspect module
dependencies, cycles, PHP syntax, template links, configuration schemas,
example environment keys and cache status. Download the report or open
the recovery tools for modules and configuration. An absent example key
may be optional or supplied by the host. This local report is separate
from the per-module release checks below.

Under **Release preparation**, select module or project PHPUnit to include
tests in a readiness run. Optionally include configuration validation and
migration status. **Performance budgets** adds optional duration and SQL
query limits to every smoke check. A query budget of zero requires no SQL.
The readiness report lists measurements by path. An exceeded limit blocks
packaging until a passing run. Save the limits with the environment profile.
Enter up to ten guest GET checks such as
`/health=200, /account=302`. Use a disposable development checkout and test
database. Tests and requests execute application code. After confirmation,
Studio collects the results, checks the source digest again and offers the
ZIP and deployment plan only if all selected checks pass. Review the report
to see which checks ran. Select **Target environment** and **Save release
profile** to reuse the checks, required config filenames and migration
strategy for this module. Use **Load release profile** to restore them.
Studio checks required PHP files and their sibling schemas when present,
and includes their hashes in the release
digest. Profiles guide the deployment plan. They do not switch environments,
store credentials, run migrations, change CI or deploy the application.

- In the source editor, use **Definition** for indexed PHP declarations and
  **References** for a whole-word text search. Text matches include comments.
  **Snippets** saves reusable text in the current browser by project and file
  extension. Press Ctrl + Space for Twig or PHP suggestions.
  **Whole words** also applies to case-sensitive replacements. Review
  each affected directory before applying.
- For standard two-sided Git conflicts, choose **Resolve markers**. Compare
  the left and right sides of each conflict and choose Left, Right or Both.
  **Update editor buffer** leaves the result open for editing. Review the
  file before saving and staging it. Nested and diff3 markers need manual edits.
- Under **Visual builder → Workflow debugger and regression cases**, enter
  up to 100 examples with `input` and `expected` objects. Try the Orders starter
  with `[{"input":{"status":"Draft"},"expected":{"status":"Pending"}}]`.
  **Suggest branch cases** generates up to 100 examples for the selected
  event, including values on either side of numeric thresholds. Inspect
  the suggestions before choosing **Use suggested cases**, which replaces
  the current test input. Expected values reflect the current workflow.
  Check them against business requirements before keeping them as regression
  tests. Run the cases to see actual coverage.
  **Single step** pauses before each rule. **Continue** runs to the next
  breakpoint or the end. Coverage counts branches exercised in the selected
  event. This simulation covers ordered field assignments on normalized
  values. Test actual validation, access, calculations and side effects
  separately. **Save assignments** keeps conditions and assignments for
  reuse with the same field names. Notification settings stay separate.
- In **Test studio**, build up to 20 guest GET cases using **Add guest case**.
  **Run regression suite** makes real local requests. Use repeatable routes
  on a disposable application. Export results before leaving the tool.
- In **Integrations**, choose **Download OpenAPI** to validate a proposed
  endpoint and download a draft OpenAPI 3.1 contract for its mapped fields.
  Check application-specific formats, validation and authentication before
  sharing the contract.
- **Translations → Compare translations** checks the current draft against
  a saved locale. Filter for missing entries and placeholder differences.
- Under **Operations**, profile a guest path without query parameters to save
  median and p95 timings locally in the browser. Compare under similar load.
- **Versions → Review notes** records comments and decisions on a snapshot.
  **Release preparation** resolves template references declared in module
  designs, including nested project and module components. Missing references,
  cycles and unavailable parent layouts fail the check. Changing a linked
  source or blueprint invalidates the previous report. Shared project files
  still ship separately. Check dynamic includes in handwritten code manually.
  **Release preparation → Deployment plan** records backup and previous
  release identifiers and exports a checklist after rechecking the source.
  Review notes are local to this checkout, with self-reported names. They
  do not authorize deployment. The exported checklist runs no commands.

## Visual template builder

Drag a layer to move it or hold **Alt** while dropping it to create a
copy. The existing duplicate action also works without dragging. To
try a narrow screen, open **Canvas settings → Responsive preview** and
drag the width slider or choose a preset. **Fit workspace** returns to
the default desktop width.

Under **Layer styling → Copy responsive styling**, choose the target
breakpoint. **Copy to breakpoint** copies explicit styling from the
current scope and keeps unrelated overrides. Changes support Undo.

<!-- {% raw %} -->

Open **Templates** in the sidebar or **Design view** from a module's editor.
Choose **Project · templates/** or a module in **Destination**. Leave
**Folder** empty for a root view. Enter names without a file extension.

| Destination | Folder | View name | File | Render name |
|---|---|---|---|---|
| Project | empty | welcome | `templates/welcome.twig` | `welcome` |
| Project | admin/dark | home | `templates/admin/dark/home.twig` | `admin/dark/home` |
| Project | client | account | `templates/client/account.php` | `client/account` |
| Billing/Invoice with ID Invoice | components | total | `modules/Billing/Invoice/Templates/components/total.php` | `@Invoice/components/total` |

Hover over an icon or focus it with Tab to see its name. The curved arrows
undo and redo changes. The eye opens **Full preview**. The monitor, tablet
and phone switch the canvas width and the corresponding style scope.

The second toolbar opens **Layout & routing**, **Template packages**,
**Drafts and presets**, **Theme and breakpoints** and **Import layers**, in
that order. Use **Layout & routing** for template type, parent layout,
header, footer and module page settings. The two panel icons on the right
toggle **Layers** and **Inspector** on desktop or jump to them on a small screen. Desktop panel visibility and zoom persist
in this browser. Zoom changes the editing surface, leaving the exported
template unchanged.

The full-screen icon (F2) moves the navigator and panel controls to a
compact desktop rail. Select it again or press Escape to return. Use the
folder icon for **Template navigator**. Filter saved project and module
templates by name, kind or dependency direction. Opening a result pins
the current workspace in memory. Return via its named tab. Save or review
important work before closing the browser.

Choose **Insert linked** to reference an existing design and **Edit linked
original** to change its shared source. Property mappings and styling on
the instance stay local. Reopen or refresh a preview to see saved changes.
**Preview other open drafts** opts into unsaved linked designs.

Drag either desktop panel divider to resize it. Focus the divider and use
the arrow keys to adjust it by 8 pixels, or hold Shift for 32 pixels.
Double-click to reset. Studio remembers widths in the current browser.

Use the arrow beside a container to fold its children. The pencil in the
inspector sets a layer name for the editor. Shift-click a sibling in the
list or canvas to select a range, then choose **Group selected layers**.
Grouping creates a stack in document order. **Ungroup** removes the
wrapper and its styles. Unlock layers and remove repetition, conditions
or free positioning before ungrouping.

The layer list shows the full nested structure. Select a child directly,
then use its floating toolbar to move, duplicate or delete it. Choose an
ancestor in the toolbar to select its container. A blue line marks where
a dropped layer will go. Drop near the middle of a container to nest
a layer, or near an edge to place it alongside the container.

Drag a quick insert tile onto a layer to place it above or below, or onto a
container to nest it. Alternatively, search and press Enter to insert after the
selected layer. **Page starters** replaces the block list. Use Undo to recover
the previous list. Choose **Layer styling → Style scope** to preview hover,
focus or active styles on the selected layer. Return to Base for normal
interaction. Open **Canvas settings** below the preview for custom width,
resize snapping, alignment guides and sample states.

**Import layers** accepts pasted markup or a local fragment up to 100 KB.
Simple bindings such as `<?= $customer['name'] ?>` and `{{customer.name}}`
become editable data references. Inspect the proposed layers and select
which ones to insert or use to replace the selected layer. This conversion
drops styles, scripts and some nested markup. Separate conditional logic,
filters and loops before importing. Keep the original file for comparison.

**New template set** uses a standalone page to create a home view, layout,
header and footer under a folder such as `sky`, `admin/sky` or
`client/sky`. Review all four templates and their four design files together. Open each from
**Design** to edit it independently. You can render the full path immediately.
To use theme switching, [register the theme](../reference/templates.md#themes)
and assign it to routes. Studio leaves application configuration unchanged.

### Build a shared layout

1. Start with **Blank page** and choose **Header** in **Template type**.
   Add a heading, logo or links, name the view and save it. Repeat for
   **Footer**. Choose **Partial** for other reusable sections.
2. Start another blank design and choose **Layout**. Pick **Header view**
   and **Footer view**. Studio inserts a named `content` block. Drag it into
   position. Insert another **Block** for each optional area, such as
   `banner`. Provide fallback text to display when a page leaves it empty.
3. Save the layout. Open a **Page** and select **Extend layout**. Choose
   **Layout block** on each item to place it in the layout. Items default
   to `content`. Keep block names stable across pages using a layout.
4. Insert **Require** for a required project or module view. Like **Component**,
   it supports property mapping and resolves through the view registry.
   A required view must exist at review time.
5. Use **Full preview** to check the assembled page at desktop, tablet and
   mobile widths with sample data. Save shared views before previewing
   dependent pages. Handwritten templates appear as placeholders.

Pages and layouts can extend a parent across PHP and Twig engines. A nested layout fills its parent’s `content` block. Changes to
shared views appear on the next render. Existing standalone pages keep their
original structure until you select a layout.

### Compose layouts with named slots

Insert a **Component** and select a saved layout. Map its properties and
choose a saved template for each named block in the slot controls. For
example, map the sidebar to a navigation template and the main block to a
module dashboard. Leave a slot empty for the layout default. Preview the
composition and review the generated PHP or Twig before saving.

### Insert a bound grid

Run a query and open **Query and results → Map template fields**. For an
API response, enter a dotted **JSON field path** such as `data.items`
before sending. Studio offers scalar fields from the first object. Select
up to twelve names and choose **Use in Templates**. Only names transfer
in memory. Query labels such as `orders.total` become `orders_total`.

Open **Record data and dependencies**. Choose mapped fields, selected
model fields or a record source. Set the columns per record and optionally
choose a shared component. **Insert bound grid** creates a repeating
container with a nested panel and individual editable fields. Change
**Design tokens** to restyle the panel, display and body variants.
Preview uses compatible sample rows or generates placeholders.
At runtime pass `rows` to the PHP or Twig template. Each card uses
`item`. Published application pages can supply saved queries directly.
For API data the application handler supplies the selected fields and
enforces access. Studio does not embed API tokens or fetch URLs in templates.

### Publish a live template page

1. Save the design in PHP or Twig. Under **Routes**, select the module
   that owns the records and open **Generate a page controller**. You
   can also start in **Templates → Layout & routing → Use a saved view in
   a module**.
2. Select the saved module or project view, choose a page name and enter
   an unused GET path. In **Controller and access**, select **Load
   providers**. Choose **Records** for the generated record fields or
   select a generated GET API for its mapped names. Check the fields to
   pass to the template. Hand-edited API controllers and services require
   manual integration.
3. **Review page** shows the signed-in route and controller. The controller
   calls the local handler directly, passes `q`, `id` and `page`, unwraps
   the API envelope and supplies `rows`, `record` and `count`. The route
   uses the record capability and any mapped API rate limit. The handler
   still checks its endpoint role. An in-process call skips the original
   route’s dispatch checks. Review any additional policies
   before exposing the new page.

For saved SQL queries use **Application pages**. For standalone models use **Model columns**
when all matching rows may be shown to the selected capability.

### Work with linked instances

In **Canvas settings**, enable **Follow selected layer** to position the
floating controls near the active layer. The resize grid also snaps free
positions. Hold Alt while moving to bypass snapping. Right-click a layer
to select siblings and group them in the toolbar. Select a linked component
to edit its properties, variants and slots. **Sync** copies these settings
to other unlocked instances of the same reference and type within this
design. Edit the linked original to change shared markup across templates.

### Containers, dashboards and data

1. Insert a **Container**. Choose Grid for responsive columns, Row for
   wrapping horizontal content or Stack for a vertical layout. Drag an item
   onto the container or select **Edit children**. **Up one level** navigates
   to its parent and **Move out** lifts the selected item one level. Designs
   support 80 items in total and up to five nested containers.
2. In **Layer styling**, adjust padding, width, corner radius, font size and
   colors. The same settings appear in the canvas and both generated engines.
3. Under **Record data and dependencies**, select a Studio module and choose
   **Generate sample rows**. Select a text or metric item and use **Bind field**.
   A single value comes from `record`. A list uses `item` while iterating over
   `rows`. A table accepts a comma-separated list of field names.
4. Use **Dashboard** as a starting point or insert **Metric** and **Chart**.
   The chart displays a meter for each record using a label column, numeric
   value column and positive maximum. Preview data is capped at 30 chart rows.
   Set **Sample state** to try empty, loading and error bindings. Add a block
   with a visibility key of `empty`, `loading` or `error` to customize each state.
5. Save the design and select it above a module form. Other handlers must
   supply the bound values. Choosing a source in Studio only discovers fields
   and generates examples. **Load local records** explicitly reads up to
   25 rows through the development database explorer. The template still
   relies on the handler for data. Local samples stay out of saved designs.
6. Use **Preview record** to switch the single `record` binding while
   keeping the collection in `rows`. In supported text fields, place the
   cursor or select a range, then choose **Insert data binding**. Studio
   inserts a path such as `{{customer.name}}` in the text.

### Responsive design and interactive preview

Use **Quick styling** in the floating selection toolbar to edit size,
weight, colors, spacing and link destinations on the canvas. Open
**Layer styling → Edge spacing** to override individual padding or margin
values from 0 to 100 pixels. Clear an edge to inherit the uniform value.

**Responsive regression checks** renders the current sample at every configured
width, including custom breakpoints. Defaults are 1280, 768 and 360 pixels. Save a baseline, edit the design and run **Check responsive
layout** to find changed layer positions, dimensions, styles and horizontal
overflow. Download the comparison before changing the design again.
The baseline stores measurements in this browser, with a separate key for
each workspace, template reference and engine. It excludes images and
sample text. Use the same browser, fonts and sample data when comparing.
Review colors, images, keyboard behavior and text changes separately.

Changing the preview device selects the corresponding style scope.
Desktop edits base styles. Check the active scope before changing a value.
Open **Design checks** and select a layer warning to inspect it. Contrast
warnings compare explicit foreground and background pairs using a 4.5
threshold. Verify inherited colors and rendered states separately.

Choose **Resize grid** to snap widths to four, eight or twelve columns of
the available space. Select a layer and drag its resize handle or use Left
and Right on the handle. Desktop changes the base width. Tablet and Mobile
write overrides for the selected device. Free mode uses percentage widths.
Under **Page styles → Custom widths**, add up to six extra maximum
widths in pixels. Use unique capitalized names such as Laptop. Select the
name in **Style scope** to edit its overrides. Narrower widths inherit the
wider styles. Removing a width deactivates its overrides. Reusing the same
name restores them. The default tablet and mobile limits remain adjustable
under **Theme and breakpoints**.

Double-click a selected text layer to edit it. Enter commits and Escape
cancels. Drag the blue resize handle or focus it and use the arrow keys.
The four green edge handles adjust padding. Hold Shift to adjust margin.
Use the arrow keys for one-pixel changes. Changes apply to the active width.

For a Component or Require layer, open **Component properties** and add a
property name and source binding such as `number` and `customer.name`.
The mapping editor and the property rows share one value. An empty mapping
passes all view data. When the referenced design is a layout, assign each
named slot a view or leave it empty to use the fallback.

For a **Container**, choose Grid for fixed columns or automatic sizing,
Row for wrapping flex items, Stack for a vertical layout or Free for
dragging children within a fixed-height area. Use **Lock position** to
prevent direct dragging. Hidden layers remain accessible in the layer
list. Right-click a layer for quick actions. **Copy layer** and **Paste
layer** work across designs in one Studio tab.

Open **Theme and breakpoints** on a layout to set typography, dark colors
and custom width thresholds. System follows the device color preference.
Use separate layouts for admin and client templates. Inherit uses the
enclosing layout's font and CSS variables. Select **Theme accent text**
to use the shared accent. Set transition time on the base layer and
change scale in Hover or Focus for a transition. **Entrance animation**
offers Fade, Rise and Slide and respects reduced motion preferences.

Under **Layer styling**, set a base style and add overrides for tablets
(up to 900 px), phones (up to 540 px), hover, focus or active states.
**Design checks** highlights common accessibility issues. Check the
rendered application with a keyboard as well.

For repeating cards, set **Repeat collection** on a container to `rows`
and bind a child to `{{item.name}}`. The canvas shows up to 20 items per
container. Add a **Menu** with local links and assign each destination a
unique **Preview path**. Save the destinations and use **Full preview** to
follow those links. Preview paths do not register application routes.

**Sample role** supplies example role bindings. **Preview other open drafts**
uses changed designs held in memory in this tab. Reopen a design if its
saved revision changes. Preview simulates template output without submitting
forms or checking the application's access rules.

### Share a template package

Open a saved project template and use **Template packages** to export its
design and referenced project designs. Install the listed modules and
copy any image assets separately. Choose the JSON package and use **Review
import** to inspect up to 40 designs together before applying. Existing
views are preserved. Use **Backups** to undo the installation.

For an **Image**, open **Browse images** to search and favorite existing
assets. Studio indexes up to 1,000 files in public, module and template asset
directories. The canvas previews local PNG, JPEG, WebP and GIF files up to
1 MB. Other images use placeholders. Use **Media** to upload a PNG,
JPEG or WebP or select an existing raster image. Choose a centered crop,
maximum width, output quality and a name such as `catalog/card.webp`.
**Save optimized copy** writes a new file under `public/assets/studio/`
immediately. GD with WebP support is required. The processed image must
fit 1 MB. **Move original** renames an existing Studio upload after
confirmation. Update references yourself. Media changes are outside
Studio's source history.

**Generated source** follows edits and engine changes. Choose **Edit design
JSON** to edit the structured blueprint, then **Update canvas** to validate it
and refresh the visual editor.

### Work with hand-edited source

For a saved PHP or Twig design, choose **Edit saved source**. Studio shows
the generated version alongside an editable result. When the saved file
has custom changes, reviewing the design opens this comparison automatically.
Keep the same engine during a merge.

- Choose **Sync text to canvas** for text edits that preserve the existing
  bindings. Studio updates the draft only if regenerating the edited layers
  reproduces the source exactly. Review and apply separately to save.
- For custom markup or logic, inspect the editable result. Studio combines
  independent edits when it can. If changes overlap or the original version
  is unavailable, the result starts with the disk file. Use the arrows to
  copy individual changes or edit the result directly. **Use canvas version**
  replaces the editable result with generated code. **Reset to disk**
  restores the saved file in the editor. Neither action writes to disk.
  To resolve a conflict by saving just the design while keeping the file
  unchanged, select the checkbox below the comparison.
- Choose **Review merged template** to inspect the final diff. Cancel to
  keep editing or apply to save. If the disk file changed, reopen the
  comparison before applying.

The canvas previews the structured layers only. Handwritten code stays in
the template file and requires review on subsequent design changes. Keep
visual parent layouts fully generated so Studio can resolve them.

### Design and reuse

Select a layer and expand **Visibility and data**. Choose a data key and
test truthiness, emptiness, equality or a numeric threshold. Compare with
a constant or another data key. Transform bound text with upper case,
lower case or trim. Inside repeated containers, use `item.price` to compare
each row. **Layer effects** controls opacity, overflow and border pattern.

Under **Shared sections and logic**, name a preset and save the entire
layer tree or just its visibility, transformation and repetition settings.
Choose a saved version and **Use version** to apply it to a selected layer.
Sections replace the selected tree. Refresh a named section explicitly
to adopt changes. Use a linked component for automatic reuse at runtime.

On a **Component** or **Require** layer, expand **Fixed properties and
variants**. Combine mapped inputs with text, integer, number or boolean
constants. Save a named variant to reuse the properties, slots and styling
for the same component. Both PHP and Twig support these values.

Review audit suggestions for generic links, heading order, narrow grids,
small text and contrast across breakpoints. Preview suggested fixes and
use undo as needed. Check the rendered page with a keyboard and assistive
technology as well.

- Insert titles, headings, text, columns, tables, callouts, dividers, local
  images and links. Drag a block in the list or preview, or use the arrow
  buttons. Select a block to edit it. Undo and redo cover layout edits.
- Use `{{number}}` and `{{customer.name}}` to bind scalar values and nested
  arrays. Twig uses HTML autoescaping and PHP views use LPHP’s `$e` helper.
  Enter table columns as a comma-separated list of keys such as
  `description, quantity, amount`. Tables iterate over `$rows`.
- Adjust colors, width and spacing, switch between desktop, tablet and mobile,
  and edit the preview's sample JSON. The sample
  data stays out of the generated templates and layout files.
- To create a sign-in-required page, supply an unused GET path such as
  `/billing/summary`. The preview includes a new HTTP handler and the
  registration in `module.php`. Pass real application data in the handler
  when the view needs it. Leave this field blank to generate only the view.
- Review and apply the diff. Commit both `Templates/invoice.twig` and
  `Templates/invoice.studio.json`. Reopen the design from the dropdown or
  use **Copy design** to save in another location. Studio checks the source hash before regenerating.
  Merge custom changes or save a separate copy. Use **Drafts and presets** to recover local work. Select the project or module under **Backups** to restore changes.
- Insert a **Component** to render a saved project or module view, including
  both PHP and Twig. For example, add `@Invoice/components/total` to a client dashboard
  or `components/header` to a module. A blank mapping passes all view data.
  Use `title=customer.name, rows=items` to pass only those two named values.
  Studio previews saved layouts recursively and shows placeholders for
  handwritten code. Runtime theme overrides may change the result.
- Use **List** with collection key `items` and text `{{item.name}}` for
  repeating rows. **Show when data key is truthy** accepts a nested key
  such as `account.active`. Hidden blocks stay selectable in the block list.
- Under **Model fields**, select a module model and check the properties you
  want to display. **Insert selected fields** creates bindings and sample data.
  Copy the displayed PHP mapping into your handler after loading and authorizing
  the model. Studio reads class declarations in `Model/*.php` without querying
  records. Only pass data suitable for the current viewer.
- **Use a saved view in a module** creates a signed-in GET route and handler
  for the selected project or module view. Pass real data in the handler.
  Declare dependencies when using another module's components. Commit shared
  project views separately from module ZIP exports.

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

In **Dependencies**, select a module to see which modules depend on it
directly and through other modules. The impact list shows one path per
dependent and flags cycles involving the selection. A separate list traces
the use of its views through saved template design metadata. Computed PHP
dependencies and hand-written includes require a source review.

**Git** reads status and staged and unstaged diffs for the selected module
using the installed Git CLI. Untracked files appear in status. Create a
local branch from HEAD or switch to an existing local branch. Switching
affects the entire checkout and reloads Studio. Save open edits and commit
or stash working tree changes first. For repositories with an initial commit, select
changed tracked source files and enter a message. Review the diff from HEAD
before committing. The commit includes the entire working copy of each
selected file, including unstaged edits. Other staged paths stay staged.
Stage new files separately. Studio does not push commits.

## Schema and form design

- New tables get an auto-incrementing id. Optional timestamps are maintained by
  the generated handler in UTC. Soft deletes add `deleted_at`, set it on
  deletion and exclude deleted rows from the generated queries.
- Use a bigInteger with **References** set to the parent table for a foreign
  key to its id. Add a unique index for one-to-one. A pivot table creates two
  foreign keys and a unique pair. Referenced tables must exist first. The
  generated dropdown lists up to 500 IDs. Use **Join display field** in the visual builder to generate association controls.
- Composite indexes take comma-separated column names. Use 0 or 1 for boolean
  defaults. Text columns have no portable SQL default or index.
- **Database** uses the default application connection. Browse columns,
  relationships and records in pages of 25. Common sensitive column names are
  omitted. Other fields may still contain private data. Use a development copy.
  **Compare blueprint** shows database and blueprint types side by side.
  **Build from table** infers fields for a new module and skips table creation.
  Verify the generated types, defaults, constraints and id generation. SQLite
  often stores different logical types using the same underlying type.
- **Compare schemas and connect tables** compares columns between two tables.
  Drag a child column onto a parent ID, or select both endpoints using the
  keyboard. Check the SQL types and choose an on-delete policy.
  Review a foreign key migration for an existing column and its inverse on
  MySQL or PostgreSQL. Check the types and existing values first. On SQLite
  define the relationship during creation. **Widen column**
  on PostgreSQL supports smallint to integer, integer to bigint and bounded varchar to
  text. MySQL supports smallint to integer and integer to bigint for plain
  signed columns without indexes, defaults or comments. Review dependent constraints and adjust model types separately.
  Rollback requires all values to fit the original type. Other conversions
  and table rebuilds need a custom migration.
- In **Database → Relationships**, drag table headers or focus one and use
  the arrow keys. Drag an unlinked column to a table ID or use **Connect
  column** and **Connect to ID**. The dashed edge previews the relationship.
  Check existing values and column types. **Review connection** drafts a
  foreign key migration for MySQL and PostgreSQL. SQLite connections are
  preview-only because adding the constraint needs a table rebuild.
  **Draft migration** creates a draft for a new child table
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
  Use text columns for these controls. Custom controls get a partial under
  `Templates/Fields/`. The control must submit the configured field name.
- Image uploads support JPEG, PNG and WebP. File controls also accept PDF
  and plain text. They need PHP fileinfo and writable default storage. The
  generated handler stores a path and limits files to 5 MB. Add project-specific
  download rules and cleanup of replaced files before deployment.
- A navigation partial is generated as `Templates/navigation.twig` or `Templates/navigation.php` for HTML CRUD.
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
| Ctrl or Cmd + Z / Y | Undo or redo in the active builder outside text inputs |
| Ctrl or Cmd + Alt + Z / Y | Undo or redo across builders |
| F2 / Escape | Toggle focus mode or leave it |
| Ctrl + Space | Complete names and PHP snippets |
| F12 | Find matching declarations in the module index |

The editor keeps open tabs in memory and saves a recovery copy of each
modified source file in this tab’s session storage. After reloading, open
the same file to recover it. If the file changed on disk, Studio shows a
comparison. **Load draft into editor** changes the buffer only. Cancelling
keeps the disk version open and leaves the recovery copy available until
you edit the file, explicitly reload it or close its tab. Closing the
browser tab or clearing site data can remove recovery copies.
Use **Format** for PHP or JSON. **Review edits** shows a side-by-side diff.
Saving refuses stale revisions and backs up originals under
`system/Backups/studio/`. **History** loads a backup into the editor for review.
**Reload file** reads the current disk version.

Optional **Type info** uses an installed PHPActor executable. Set
`STUDIO_PHPACTOR` to its absolute executable path before starting Studio.
Each lookup opens a short-lived language server session for the current buffer.
Word completion and symbol search work without PHPActor.

### Regenerate without rewriting custom methods

Studio tracks hashes for generated form scripts, switch styles and webhook
jobs. When regenerating, review upgrades of files matching their saved hashes.
Customized files and older assets without a recorded hash are preserved.
Check them against fresh output when adopting a feature that needs newer assets.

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
  **Route registration order** reorders intact Studio blocks in one module
  by drag or keyboard. Existing handwritten blocks stay in place. Inspect
  broad parameter routes next to specific paths before applying. Studio
  detects equivalent parameter paths such as `/orders/{id}` and
  `/orders/{number}` for the same method. In **Request lifecycle**, use
  **Load roles and routes** to simulate declared roles and inherited grants.
  A capability requires login even if the login checkbox is cleared.
  A standalone HTTP or CLI starter still needs registration in `module.php`.
- **Permissions** lists declarations and adds capabilities or new roles.
  **Role inheritance and simulator** lets a new role inherit declared
  parents. **Simulate route access** compares direct and inherited grants
  with registered route capabilities. This checks grants only. Authentication,
  record policies and application hooks may still deny a request.
  Use **Source role** to copy effective grants into a new role. Choose
  **Edit existing role** to change its direct grants while preserving
  inherited roles. Review the generated change to the declaring module.
  Computed or ambiguous declarations need the source editor. Editing a
  generated role customizes the access block and can limit regeneration.
- **Translations** compares flat PHP string arrays across locales. Empty
  entries show missing translations. Review before switching locales. Use the
  source editor for nested arrays and computed translations.

## JSON endpoints and runtime preview

Under **Integrations**, select a records module and enabled operation.
Map stored field names to JSON keys. Review the new route and handler.
GET returns the selected fields. POST accepts incoming JSON and PUT accepts
a full update with `?id=`. Map all editable fields for writes. Both use
the records handler and return the saved ID under **Returned ID key**.

Expand **Controller and service action** to generate a separate service in
`Services/`. The HTTP controller calls `listing`, `create` or `update`
according to the chosen operation. For POST and PUT, enabling transactions
also generates a service. Exceptions and error responses roll back changes
on the default database connection. Mail, external requests, other
connections and file changes cannot be rolled back with that transaction.

**Test in API client** copies the sample body. Replace example values and
the record ID before sending. These endpoints require
the application's usual authentication, capability and CSRF checks.
Incoming webhook clients need a compatible authentication flow. For
outgoing notifications, set **Outgoing HTTPS webhook** on a visual workflow
rule. The generated application queues a job with the table, record ID,
field and assigned value. Configure a persistent queue and run a worker for
asynchronous delivery and retries. A synchronous queue runs inline.
Receivers should deduplicate deliveries by the Idempotency-Key header.

**Workflow runs** reads delivery outcomes from
`system/Logs/studio-workflows.jsonl` and lists failed generated jobs marked
with `STUDIO_JOB`, including scheduled reports. Check the receiver before
retrying. A failed attempt may have reached it.

**Routes** shows route metadata and request lifecycle hooks. LPHP uses
listeners such as `dispatch.before` for cross-cutting behavior.

In **API client**, choose **Render guest GET** to see the application's
response, timing and observed queries. The embedded preview disables
scripts, external assets and form submissions. **Reload on module changes**
checks the chosen module's file metadata and repeats GET on changes.
Use only routes suitable for repeated requests. A missing or protected
route will show the application's actual guest response.

Expand **SQL timeline** on a response with observed queries to inspect
each statement's start offset and duration. Bound values are excluded.

For PHP breakpoints, enable Xdebug 3 for CLI PHP and restart Studio.
Start a trusted IDE listener on `127.0.0.1:9003` and set a breakpoint in
the handler. **PHP breakpoints** offers a VS Code configuration for a PHP
debug adapter. Merge it with any existing launch configuration. **Debug
guest GET** stops automatic reload and sends one guest request through
the local worker. Step and inspect variables in your IDE. Resume within
180 seconds. Pauses affect timings, so profile separately.

## Documentation and profiling

Open **Documentation** and choose a module to generate Markdown covering
its requirements, fields, workflows, runtime routes and files. Filter the
route list and choose **Open request** to prepare a local API call. Replace
path placeholders before dispatch. Studio boots the application to inspect
runtime declarations. The profiler groups repeated SQL by connection and
statement and shows query time, remaining request time and worker peak memory.

### Turn a profile into a regression test

1. Send a request in **API client**. Under **Compare request performance**,
   choose **Pin baseline**. Repeat the same method and path with equivalent
   data to compare duration, SQL count, SQL time and peak memory. The
   baseline lasts until you leave the client.
2. For a guest GET, **Create regression case** carries the path, HTTP
   status, query count and a suggested time limit into **Test studio**.
   Adjust the limits for your test environment. Blank limits disable
   those checks. Add response assertions using **Add step**.
3. Choose **Add guest case** and **Run regression suite**. Under
   **Performance limits and suite files**, export the cases as JSON to
   reuse them. **Import cases** appends cases without running requests.
   Review paths and assertions for private data before sharing. A suite
   can include up to 20 guest GET cases.

## Inspect and run

The dashboard shows local modules, recent selections and source checks.
**Inspector** shows dependencies, customized files, runtime services,
hooks, filters and routes. **API client** defaults to guest requests to the
local application and shows response timing and SQL executed during request
handling. It does not forward a browser login. **Request options** lets
you add query parameters, assert a status and check that a JSON field exists.
For local endpoints that accept bearer authentication, use a disposable
development token. Studio clears the input on send. The application receives
the header and may log request details. Guest previews and regression
suites remain separate from authenticated requests.

**Logs** filters the latest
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

### Check the target runtime

Open **Release preparation** and expand **Target runtime compatibility**.
Download and inspect the CLI probe. Run it on the intended target using
the same PHP installation as the application.

```sh
php studio-runtime.php > runtime.json
```

The report contains the PHP version, installed extensions and PDO driver
names. It omits environment values and credentials. Select the required
driver, import the JSON and choose **Compare target**. The comparison
covers LPHP's base PHP and extension requirements and your driver choice.
Verify module-specific requirements, PHP configuration, filesystem
permissions and the web runtime separately. CLI and web PHP can differ.

Run readiness checks for the selected module. Open **Review route access**
to examine login and capability requirements, rate limits, signatures and
CSRF exemptions. Review every guest write route against its intended
authentication and record policies. Changes to the reviewed route metadata
require a fresh readiness report. The deployment plan includes the target
comparison if supplied. A failed comparison blocks export until resolved.
An unchecked target is explicitly labeled. Studio leaves deployment to
your release process.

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

## Local extensions and optional assistant

Open **Extensions** for downloadable examples and available field and layer
names. Save a JSON file such as `tools/studio-extensions/welcome.json` and
reopen Extensions. A component definition can look like this.

```json
{
  "version": 2,
  "type": "component",
  "title": "Welcome panel",
  "items": [
    {"type": "Heading", "text": "Welcome"},
    {"type": "Text", "text": "Choose a report to get started."}
  ]
}
```

Use `template` for a page starter or `module` for a list of fields with
`type` and `label`. Limit each file to 100 KB and each list to 80 items.
For a `theme`, supply a `theme` object in place of items. Set the top-level
`extends` to the parent theme filename without its extension. Child values
override inherited ones. Applying a preset copies its settings into the
design. Studio reads version 1 item presets using their old `name` field.
Opening a legacy builder design upgrades switch widgets to toggles in
memory. Review the changes before saving.

To enable suggestions, start a local chat completions service and make
sure PHP CLI has cURL. The bundled adapter connects to the loopback
address at the selected port. Choose a service supporting JSON Schema
structured output. The bundled adapter requests up to eight modules, fields or layers
per starter. Review names, field types and repeated suggestions before saving.

```sh
chmod +x tools/studio/assistant-local.php
STUDIO_ASSISTANT="$PWD/tools/studio/assistant-local.php" STUDIO_MODEL_PORT=8080 STUDIO_MODEL=local php laika studio:serve
```

A custom provider must be a trusted executable. It receives JSON on stdin
such as `{"version":2,"task":"module","prompt":"Create a customer directory"}`.
Studio sends the task and prompt without appending project files. Return
one application, module or template definition on stdout for those tasks. For
`relationships`, `explain`, `tests` and `documentation`, return a text
suggestion such as `{"version":2,"type":"answer","title":"Notes","text":"..."}`.
Review suggestions in the builder or download the text.

## Development checks

From a source checkout, run `php tools/studio/release-check.php /tmp/studio-dev.zip`
with a new output path. This builds a development ZIP, verifies the manifest
and routed assets, checks a clean extraction and a simulated upgrade, and
times a 60-layer preview. It also indexes 5,000 modules and 5,000 templates.
Pass a trusted previous Studio source directory as the second argument
to run its generator, upgrade a sample module and check that a customized
handler survives. This executes PHP from that directory.

From the project root, run the Studio PHP tests and browser checks.
Each browser run uses Playwright from `tools/editor/node_modules` and a temporary
project with its own SQLite database.

Run framework tests from a clean checkout. The framework's shared test
helper selects the fixture connections, and showcase benchmarks disable
local connections. Custom tests, application code and commands that boot
the project directly can still read local configuration. Use disposable
databases for those checks and any explicitly configured test DSNs.

```sh
vendor/bin/phpunit tools/studio/StudioTest.php
php tools/studio/database-test.php
npm ci --prefix tools/editor
tools/editor/node_modules/.bin/playwright install chromium firefox webkit
for browser in chromium firefox webkit
do
    node tools/studio/browser-test.mjs "$browser" || exit 1
done
node tools/studio/fresh-test.mjs
node tools/studio/config-test.mjs chromium
node tools/studio/config-test.mjs firefox
node tools/studio/config-test.mjs webkit
node tools/studio/ui-test.mjs
node tools/studio/ui-test.mjs --iphone
```

The UI suite runs axe checks in light and dark mode and exercises keyboard
navigation, recovery after external edits and a 10,000-row grid. Chromium
compares 16 viewport screenshots of Dashboard, New module, Config manager
and Templates at 390 and 1400 pixels. The baselines in
`tools/studio/screenshots/` use Playwright on Linux with an Arial-compatible
font. The capture style also overrides the system font in the template
preview's shadow root. The live editor and generated views keep their own
typography. A difference of more than 1.2% of pixels above the color tolerance
fails the check. Review failed captures under
`tools/studio/node_modules/.visual-diffs/` or set `STUDIO_DIFF_DIR`.

For changes limited to template previews, run
`node tools/studio/ui-test.mjs --update-templates`. To refresh every
baseline after a wider redesign, run `node tools/studio/ui-test.mjs --update`
and inspect the changed PNGs before committing them. Run again without
`--update` to verify the comparisons. Test assets stay out of the Studio ZIP.
The iPhone pass runs WebKit with touch emulation. Native Safari, VoiceOver
and physical touch devices require separate manual checks.

The database check uses in-memory SQLite by default. To run against an
isolated MySQL or PostgreSQL test database, set `STUDIO_TEST_DSN`,
`STUDIO_TEST_USER` and `STUDIO_TEST_PASSWORD`. It creates and drops test
tables. CI uses disposable services. Never point it at a production database.

To rebuild the local editor and its license notices, run the following.

```sh
npm ci --prefix tools/studio
npm run build --prefix tools/studio
```
