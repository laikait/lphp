# CLI

`php laika <command>` runs a console command. The console boots the same
application HTTP does — same container, same modules, same hooks — so a command
can use everything a page can.

This page covers writing a command, how input is parsed, what the exit codes
mean, and the commands the framework ships with.

## Write a command

A command is an ordinary class. Nothing to extend, nothing to implement:

```php
final class SyncCustomers
{
    public function __construct(private readonly CustomerQuery $customers) {}

    public function __invoke(Output $output, string $since, int $limit, bool $dryRun): int
    {
        $output->line('Syncing since ' . $since);

        return 0;
    }
}
```

Then declare it in `module.php`, next to your routes:

```php
$module->commands(static function (CommandCollector $commands): void {
    $commands->add('customer:sync', SyncCustomers::class)
        ->describe('Pull customer records from the upstream system.')
        ->argument('since', 'Only records changed on or after this date.', required: false, default: 'yesterday')
        ->option('limit', 'Stop after this many records.', shortcut: 'l', default: '25')
        ->flag('dry-run', 'Report what would change without writing anything.', shortcut: 'd');
});
```

| Declares | Looks like on the command line |
|---|---|
| `argument('since', …)` | `php laika customer:sync 2026-01-01` |
| `option('limit', …, shortcut: 'l')` | `--limit=5`, `--limit 5`, `-l 5`, `-l5` |
| `flag('dry-run', …, shortcut: 'd')` | `--dry-run`, `-d`, and it is a `bool` |

Nothing is scanned. A `Commands/` folder is where these classes happen to live,
not how they are found. A file's mere existence should not change what an
application does, and what a module contributes stays readable in one file.

The handler takes the same three forms a route handler does:

```php
$commands->add('customer:sync', SyncCustomers::class);              // invokable class
$commands->add('customer:show', [ShowCustomer::class, 'show']);     // [class, method]
$commands->add('customer:count', static fn (CustomerQuery $c): string => …);  // closure
```

## How input reaches your parameters

```bash
php laika customer:sync 2026-01-01 --dry-run --limit=5
php laika customer:sync 2026-01-01 -dl5      # the same thing
```

Two rules:

- **What you declared arrives by name.** `since`, `limit` and `dry-run` become
  `$since`, `$limit` and `$dryRun`.
- **Anything with a class type arrives from the container, by type.** So a
  command that declares an argument called `output` still gets a real `Output`.

A dash is not legal in a PHP parameter name, so `--dry-run` binds to `$dryRun`.
That rename is mechanical, one-way, and applies only to names containing a dash.

Values are converted the same way route parameters are, so `"1"` means the same
thing on the command line as it does in a URL, and `--times=lots` for an
`int $times` is a usage error printed with the synopsis, not a `TypeError`.

What the parser accepts, and what it refuses:

| Written | Result |
|---|---|
| `--flag`, `--limit=50`, `--limit 50` | declared options |
| `-l 50`, `-l50`, `-abc` | shortcut, attached value, bundled flags |
| `--` | everything after it is positional |
| `--lim` for `--limit` | **refused** |
| `--limit --dry-run` | **refused** |

**Abbreviation is refused** because the abbreviation that is unique today
becomes ambiguous the day somebody adds an option, and a script written against
it breaks at a distance. For the same reason a suggested name is never run in
place of what you typed: a typo gets `Did you mean "customer:sync"?` and exit
127, so a command that deletes something is never reachable by a name its author
did not write.

**`--limit --dry-run` is refused** because reading `--dry-run` as the value would
hide a forgotten argument behind a nonsensical limit, and the run would look
like it worked.

## What to return, and what a shell sees

Return an `int` for the exit code, a `string` to print, or nothing for success.

**A `bool` is refused.** PHP's convention says `true` is success; the shell's
says `0` is. An exit code that gets it backwards turns a failed job into a green
tick.

| Code | Means |
|---|---|
| `0` | it worked |
| `1` | it ran and failed, or something threw |
| `2` | the command line was wrong — missing argument, unknown option |
| `127` | no such command |

The 2-versus-127 split earns its keep: a deployment script that mistypes a
command name and one that forgets an argument are different bugs, and a wrapper
that retries on one should not retry on the other.

Results go to standard output and complaints go to standard error, so
`laika route:list | grep customers` carries no warnings, and
`laika customer:sync 2>errors.log` separates the two.

## Help is generated

There is no second description of the interface to fall out of date:

```
$ php laika customer:sync --help
Usage:
  php laika customer:sync [since] [options]

Arguments:
  since  Only records changed on or after this date. (default: yesterday)

Options:
  -l, --limit=<value>  Stop after this many records. (default: 25)
  -d, --dry-run        Report what would change without writing anything.

Declared by module Example.
```

`php laika help` lists everything; `php laika help <name>` explains one.

## The framework's own commands are not special

Every one of these is registered through the same `CommandCollector` your module
uses, under the module name `engine`. The kernel has no idea they exist: delete
`CoreCommands` and the console still works, with fewer commands.

**Getting your bearings**

| Command | Does |
|---|---|
| `about` | Summarise this application: version, modules, routes, connections. |
| `help` | List the available commands, or explain one of them. |
| `engine:list` | List installed engine features, state and migration count. |
| `engine:status <name>` | Inspect one engine feature. |
| `engine:enable <name>` | Activate an engine feature after dependency checks. |
| `engine:disable <name>` | Disable an engine feature and retain its tables. |
| `engine:check` | Check configuration, dependencies and pending migrations. |
| `make:http ShowProduct` | Create `Http/ShowProduct.php` with an invokable request handler. |
| `make:command SyncProducts` | Create `Commands/SyncProducts.php` with an invokable CLI command. |
| `make:contract ProductStore` | Create the interface `Contracts/ProductStore.php`. |
| `make:model Product` | Create `Model/Product.php` with a nullable integer identity. |
| `make:template product-list` | Create `Templates/product-list.php`. |
| `make:asset products` | Create `assets/css/products.css`. |
| `make:lang en` | Create `lang/en.php`. |
| `make:seeder products` | Create `Database/Seeders/products.php` with a seed method to fill in. |
| `make:migration --table=product` | Generate a reversible migration in Shared or the requested `--module`. |
| `module:list` | Discovered modules, in the order they load. |
| `module:enable <name>` | Activate an installed module on this installation. |
| `module:disable <name>` | Deactivate an installed module while keeping its files and database tables. |
| `module:make` | Create a module under `modules/`, including nested group paths. Never overwrites. See [below](#modulemake). |
| `route:list` | Every registered route and its owning module. |
| `openapi:export` | The OpenAPI description of the routes marked with `openapi` meta, to stdout or `--file`; see [OpenAPI](openapi.md). |
| `openapi:docs` | `--enable` or `--disable` the docs page and its description on this machine; no flag shows what is on. |
| `openapi:auth` | `--enable` (optionally `--can=…`) or `--disable` the login the docs page and description need. |
| `asset:list` | Every published asset folder and the URL prefix it answers on. |
| `template:list` | The template search path, highest precedence first. |
| `config:list` | The configuration this process actually resolved to. |
| `config:validate` | Check enabled modules' configuration schemas and report all validation errors. |
| `system:info` | The operating system, kernel, memory, disk and load of this machine. |

**Databases**

| Command | Does |
|---|---|
| `migrate` | Run every module's pending migrations, in module order, as one batch. |
| `migrate:status` | Every migration, whether it ran, and in which batch. |
| `migrate:rollback` | Undo the last batch of migrations, newest first. |
| `db:seed` | Run every module's seeders, in module order, or one module's. |
| `localization:import` | Seed the shipped locales and messages after migrating. Use `--legacy` to import existing translation files. |

**Caches**

| Command | Does |
|---|---|
| `cache:clear` | Delete the configuration, module, template and application caches. |
| `cache:warm` | Build the production boot path: the configuration and discovery caches. |
| `cache:rebuild` | `cache:clear` then `cache:warm`, in one step. If warming fails the caches stay cleared and it exits 1. |
| `config:cache` | Compile `config/` and the defaults into one cached file. |

**Background work**

| Command | Does |
|---|---|
| `queue:work` | Run queued jobs until told to stop. |
| `queue:status` | What is waiting on each queue, and what has failed. |
| `metrics` | Print the Prometheus metrics `GET /metrics` would answer; `--clear` resets them. |
| `queue:failed` | The jobs that gave up; retry or discard them. |
| `outbox:relay` | Transfer committed outbox jobs to the configured queue. |
| `outbox:status` | Show pending jobs, their oldest age, and handoff errors. |
| `outbox:retry <id>` | Retry one deferred outbox job immediately. |
| `schedule:run` | Run whatever is due this minute. This is what cron calls. |
| `schedule:list` | Every scheduled task, when it next runs, and what is running now. |
| `schedule:unlock` | Release a schedule lock held after a machine died mid-run. |

**Security and accounts**

| Command | Does |
|---|---|
| `security:check` | Audit what this deployment actually has switched on. |
| `security:counters-prune` | Delete expired rows from the configured SQL rate-limit counter store. |
| `security:key` | Print a new `APP_KEY`. |
| `auth:access` | Every capability, every role, and which routes check them. |
| `auth:hash` | Hash a password, for seeding the first account. |
| `session:gc` | Delete sessions past their lifetime. |

**Running a server**

| Command | Does |
|---|---|
| `serve` | Run the development server in the foreground, like `composer serve`; `--host` (default `127.0.0.1`), `--port` (default `8080`). Development only. |
| `studio:serve` | Start [LPHP Studio](../guides/studio.md) locally on 127.0.0.1. Use `--port=8787` to choose the port. Skips application module boot. |
| `nginx:make` | Write the nginx server block for this application to `nginx.conf`. |
| `log:status` | Where records go, and whether they are getting there. |
| `system:cron:install` | Install the crontab line that runs `schedule:run` every minute. |
| `system:cron:list` | The jobs this application owns in the crontab. |
| `system:cron:remove` | Remove this application's crontab jobs. |
| `down` | Maintenance mode: the web gets a 503 page; `--retry`, `--message`, `--allow`, `--secret`. See [Running](../operations/running.md#maintenance-mode). |
| `up` | Leave maintenance mode. |
| `framework:update` | Update this application's copy of the framework to a newer release; `--check`, `--dry-run`, `--from=<zip>`. See [Updating the framework](../operations/updating.md). |
| `framework:rollback` | Undo the last `framework:update` from its backup. |
| `framework:manifest` | Build `framework.json` for a release. Run by the release workflow. |
| `system:systemd:generate` | Print (or `--write`) the systemd units for the queue worker and the scheduler. |
| `system:systemd:install` | Install those units, reload systemd and start them. Root only. |
| `system:systemd:remove` | Stop, disable and delete this application's units. Root only. |
| `system:service:status` | Whether a systemd service is running. |
| `system:service:restart` | Restart a service that `system.services` allows restarting. |

**MCP**

| Command | Does |
|---|---|
| `mcp:list` | Every MCP tool, resource and prompt, its module and who may use it. |
| `mcp:stdio` | Serve MCP over stdin and stdout, as a user, for a local client. |

### Add files to an existing module

The `make:*` commands target Shared by default. Use the module ID for a
grouped module too. For example, after creating `Plugins/Billing`, run

```bash
php laika make:http ShowInvoice --module=Billing
php laika make:command --name=SyncInvoices --module=Billing
php laika make:contract InvoiceStore --module=Billing
php laika make:model Invoice --module=Billing
php laika make:template invoice --module=Billing
php laika make:migration --table=invoice --module=Billing
```

Use a positional name or `--name` for each starter except migrations, which
use `--table`. Class and interface names start with an uppercase letter.
Seeder names use lowercase letters, digits and underscores. Each command
creates one file and leaves existing files alone. Engine features are read-only.
Clear a warm discovery cache when adding the first template, asset or language
directory to a module.

Choose the URL and command name in the existing `module.php`. For example,
add these declarations inside its setup closure for `Plugins/Billing`.

```php
$module->routes(static function (\App\Engine\Routing\RouteCollector $routes): void {
    $routes->get('/invoice', \App\Modules\Plugins\Billing\Http\ShowInvoice::class);
});
$module->commands(static function (\App\Engine\Cli\CommandCollector $commands): void {
    $commands->add('billing:sync', \App\Modules\Plugins\Billing\Commands\SyncInvoices::class);
});
```

See the [engine guide](../guides/engine-services.md) for feature activation
and database setup.

### `module:make`

```bash
php laika module:make Billing            # modules/Billing/module.php
php laika module:make Plugins/Billing    # modules/Plugins/Billing/module.php
php laika module:list                    # Billing is there; nothing was registered
```

Creates `module.php` and, for qualified IDs, a `module.qualified` marker. Each part of the name must be a capital
letter followed by letters, digits or underscores (`Billing`, `OrderHistory`),
which also rules out `..`, drive letters and anything that is not a name. `/`
and `\` both separate. Groups may nest to any depth supported by the filesystem.

**`--with` adds starter files**, one small working file per part, each the shape
the framework documents for it:

```bash
php laika module:make Billing --with=http,templates
php laika module:make Plugins/Billing --with=database,seeder,model
php laika module:make Billing --with=all
```

| Part | Writes |
|---|---|
| `http` | `Http/Index.php`, an invokable handler, and a `GET /billing` route in `module.php`. With `database` too, the handler lists the `name` of every row in the module's table (and, with `templates`, hands them to the template as `$rows`) |
| `command` | `Commands/BillingCommand.php` and a `billing:run` command registered in `module.php` |
| `contract` | `Contracts/BillingContract.php`, an interface |
| `model` | `Model/Billing.php`, extending `Model` |
| `database` | `Database/Migrations/<UTC timestamp>_create_billing_table.php`, a `Reversible` creating `billing` (`id`, `name`, timestamps) |
| `seeder` | `Database/Seeders/billing.php`, adding one row only if it is absent. Needs `database`, whose table it fills |
| `templates` | `Templates/index.php`, found as `@Billing/index`. With `http`, the handler renders it |
| `assets` | `assets/css/billing.css`, served at `/assets/module/Billing/css/billing.css` |
| `lang` | `lang/en.php` |

`all` is every part. Names are derived from the id: `OrderHistory` gives the
table `order_history`, the route `/order-history` and the file `order_history.php`.
An unknown part, or `seeder` without `database`, is refused before anything is
written. In a grouped module the classes are in `App\Modules\Plugins\Billing\…`.
Edit the generated files freely; nothing reads them differently from a file you wrote.

**Grouped modules** use the leaf directory as their default ID. Create a second
module with the same leaf in a different group and the generator includes its
groups in the new ID. Use `--qualified` to request this even for the first module.

```bash
php laika module:make Billing/Invoice --with=http
php laika module:make Accounting/Invoice --with=http
php laika module:make Region/Billing/Order --qualified
```

In a fresh project the IDs are `Invoice`, `Accounting_Invoice` and
`Region_Billing_Order`. A qualified module keeps its `module.qualified` marker
in version control. Its namespace follows the actual folders, for example
`App\Modules\Accounting\Invoice`. Use the runtime ID for commands,
dependencies and templates. A conflicting qualified ID still requires a
different path.

**Discovery** scans direct children of each configured root by default.
For a specific group, add its immediate parent to the list, for example
`['modules', 'modules/Region/Billing']`. To include all local groups, use

```php
// config/modules.php
return ['paths' => ['modules/**']];
```

Recursive discovery includes top-level modules and engine defaults.
It skips links and stops descending when it finds `module.php`. Keep any
external roots you use in the paths list. Refresh deployment caches after
changing roots or IDs.

When creating `Plugins/Billing`, the command handles configuration as follows.

| `config/modules.php` | What it does |
|---|---|
| group already in `modules.paths` | nothing |
| does not exist (and `paths` is the default) | creates it with `['modules', 'modules/Plugins']` |
| exists | leaves it alone and prints the line to add |

It never edits a file you wrote, since that is PHP that may hold comments or
computed values. If you use `config:cache`, rebuild it after the file changes.

It **never overwrites**: if `modules/Billing` exists, as a folder or a file, it
exits 1 and touches nothing. A group folder that differs only by case from an
existing one is refused too, because `plugins` and `Plugins` are one directory on
Windows and macOS and two on Linux. If the write fails, what the run created is
removed and it exits 1.

## If it doesn't work

| What you see | Why | Fix |
|---|---|---|
| `Did you mean …?` and exit 127 | The command name is wrong; nothing was run | Type the full name |
| Exit 2 with a synopsis | A missing argument, an unknown option, or a value of the wrong type | The message names it |
| `--lim` is not accepted | Abbreviations are refused on purpose | Write the option in full |
| A new command is missing | A module cache from `cache:warm` is in use | `php laika cache:clear` |
| An error says only "Set APP_DEBUG=1…" | The message was withheld, as it is on the web | Rerun with `APP_DEBUG=1 php laika …` |

## Why it works this way

### No `Command` base class

An architecture test asserts that nothing under `engine/Cli/` is abstract, is an
interface, or has a protected member — because a base class is how a command
stops being an ordinary object. It arrives with `$this->argument()`, then
`$this->output`, then `$this->info()`, and after that a module's command can
only be written one way.

`ConsoleKernel` and `HttpKernel` read as mirror images because they do the same
job: look a name up in a registry, parse input against what was declared, call a
handler through the container, and turn the result into something the caller
understands.

### Declarations, not a signature string

`"{user : the id} {--queue=}"` is a small language embedded in a docblock:
invisible to static analysis, and checked only when somebody runs it. A method
call per argument is longer to write, is checked by your editor as you write it,
and generates the help from the same declaration.

### Errors on a terminal

`command.matched`, `command.finished` and `command.failed` are the CLI's
lifecycle hooks. There is deliberately **no filter over parsed input**: a filter
carries a value so a module can change it, and a module silently rewriting
another module's arguments is worse than the flexibility is worth.

An exception's message obeys the same rule the web does — an `HttpException`
message is written by this framework and survives, anything else is replaced
outside debug mode. The console was the one place that did not, and a
`DatabaseException` carrying `dsn=…` into a cron log is exactly what that rule
exists to prevent.

What the console adds is a way forward: when a message is withheld it says
`Set APP_DEBUG=1 for the full message and a stack trace`, because the person
reading a console error is the person who can turn debug on.
