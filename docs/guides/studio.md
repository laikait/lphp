# LPHP Studio

Studio is a local module builder, editor and development console. It runs
without booting application modules, so you can edit a module with a PHP error. Generated modules run without Studio.

## Version history and compatibility

Studio **1.0.0-beta.1** targets LPHP 3.2.7, PHP 8.2–8.5 and builder
schema 2. Use the Studio ZIP from the matching framework release. The
manifest records both versions and a hash for each shipped file.

This beta adds the visual module and template builders, grouped module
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

### Queries and live dashboards

Use **Query builder** against a development database. Select a base table,
optionally join a second table, and pick grouping columns. For example,
group Orders by status and choose SUM of unit price multiplied by quantity.
Add filters and run the query. Inspect the SQL and download the results.
The preview limits output to 100 rows. Division by zero produces NULL.

Choose a table, KPI or bars and pin it to **Live dashboard**. The KPI uses
the last column of the first row. Bars use the first column for labels and
the magnitude of the last for lengths. Reorder widgets by dragging or using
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
   runs once per returned row. Multiply `orders_total` by `1.2` into
   `gross`, then compare `gross` with `100` and assign a label in each
   branch. For text comparisons prefix the value with a double quote,
   for example `"Open`. Keep and Exclude filter the result after the SQL
   limit. A zero divisor or nonnumeric arithmetic input produces null.
   Limits are 12 widgets, 100 rows per widget and 24 steps per widget.
5. Try the required role and a different role in **Simulate dashboard**.
   The simulation reads local data. The preview table shows intermediate
   columns too. Review the generated module, apply and download its ZIP.
   The dashboard uses the database dialect and schema present at generation.
   It reads directly from the default connection. Everyone with the selected
   role sees the same results. Add project-specific record and tenant
   restrictions before deploying where individual access differs.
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
  type and nullability. It leaves relationships, indexes, defaults and
  destructive changes for a separate migration. Review pending SQL before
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
text and Theme accent text colors in place of the page theme. Deploy the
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

### Drafts and recovery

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

Browser storage belongs to a particular host and port. Keep the same Studio
address for recovery. Drafts may contain text, field defaults and role names.
Keep private data out of designs. Review and apply writes to project files.
Use **Backups** for changes that have already been applied.

### Relationships, calculated amounts and record rules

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
  calculations. Use **Otherwise set** for the alternate outcome. Later rules see earlier assignments. The target must be an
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

Use **Earlier** and **Later** to arrange rules. Expand **After a matching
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

## Visual template builder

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

### Responsive design and interactive preview

Choose **Resize grid** to snap widths to four, eight or twelve columns of
the available space. Select a layer and drag its resize handle or use Left
and Right on the handle. Desktop changes the base width. Tablet and Mobile
write overrides for the selected device. Free mode uses percentage widths.
The existing page breakpoints determine when a saved override applies.

Double-click a selected text layer to edit it. Enter commits and Escape
cancels. Drag the resize handle or focus it and use the arrow keys.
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
and refresh the visual editor. Arbitrary PHP or Twig changes cannot be imported
as visual layers. Use the source editor for hand-maintained views.

### Design and reuse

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
  Save under another name if the source was customized. Use **Drafts and presets** to recover local work. Select the project or module under **Backups** to restore changes.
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
  A standalone HTTP or CLI starter still needs registration in `module.php`.
- **Permissions** lists declarations and adds capabilities or new roles.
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

## Documentation and profiling

Open **Documentation** and choose a module to generate Markdown covering
its requirements, fields, workflows, runtime routes and files. Filter the
route list and choose **Open request** to prepare a local API call. Replace
path placeholders before dispatch. Studio boots the application to inspect
runtime declarations. The profiler groups repeated SQL by connection and
statement and shows query time, remaining request time and worker peak memory.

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
structured output. The bundled adapter requests up to eight fields or layers
per starter. Review names, field types and repeated suggestions before saving.

```sh
chmod +x tools/studio/assistant-local.php
STUDIO_ASSISTANT="$PWD/tools/studio/assistant-local.php" STUDIO_MODEL_PORT=8080 STUDIO_MODEL=local php laika studio:serve
```

A custom provider must be a trusted executable. It receives JSON on stdin
such as `{"version":2,"task":"module","prompt":"Create a customer directory"}`.
Studio sends the task and prompt without appending project files. Return
one module or template definition on stdout for those tasks. For
`relationships`, `explain`, `tests` and `documentation`, return a text
suggestion such as `{"version":2,"type":"answer","title":"Notes","text":"..."}`.
Review suggestions in the builder or download the text.

## Development checks

From a source checkout, run `php tools/studio/release-check.php /tmp/studio-dev.zip`
with a new output path. This builds a development ZIP, verifies the manifest
and routed assets, checks a clean extraction and a simulated upgrade, and
times a 60-layer preview. It also indexes 300 modules and 300 templates.
Pass a trusted previous Studio source directory as the second argument
to run its generator, upgrade a sample module and check that a customized
handler survives. This executes PHP from that directory.

From the project root, run the Studio PHP tests and browser checks.
Each browser run uses Playwright from `tools/editor/node_modules` and a temporary
project with its own SQLite database.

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
