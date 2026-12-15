# Accounts, Workspaces, Transfers, and Notifications

Accounts, Workspaces, Transfers and Notifications ship in `engine/`.
Workspaces supplies the workspace-specific CSV handlers. Each feature
is opt-in. Enable only the ones your application uses.

```bash
php laika engine:enable Accounts
php laika engine:enable Workspaces
php laika engine:enable Transfers
php laika engine:enable Notifications
```

The commands save local activation settings. Use the matching PHP files
below for other module options or declarative deployments.
[Module activation settings](../reference/modules.md#switch-installed-modules-from-the-cli)

The starters use the default SQL connection. Configure `DB_DSN` or
`config/database.php` and run `php laika migrate` after enabling them.
If the application uses a config or discovery cache, run `php laika cache:clear`
after deployment and rebuild those caches as usual. Use `php laika module:list`
and `php laika route:list` to confirm what is active.

The three SQL engine features run their migrations on the default connection.
Use `php laika migrate --pretend` to preview pending SQL, then `php laika migrate`
and `php laika migrate:status` during deployment. A second run skips recorded
migrations. Disabling a feature retains its data. Keep Transfers, the outbox
and the inbox on this connection so export completion and notification delivery
can commit together.

To provide your own HTTP interface, set `'routes' => false` in the corresponding
`config/Accounts.php`, `config/Notifications.php` or `config/Transfers.php`.
The feature still registers its services, commands and migrations. The default
is `true`. Supply the named routes you use for links, including `accounts.accept`
for `accounts:bootstrap`. An export notification without a registered
`transfers.download` route has no link.

Every starter endpoint has a route name. Pass the name and any path
parameters to `url()`, for example
`url('workspaces.members.index', ['workspace' => $id])`. To see the names
for an enabled starter, run `php laika route:list --module=Workspaces` and
check the NAME column.

## Accounts

```php
<?php

// config/Accounts.php
return [
    'enabled' => true,
    'public_registration' => false,
];
```

Set `APP_KEY` and configure the public URL through `APP_URL`, `app.url`, or
`app.url_database`. Configure mail delivery for invitations, registration
verification, and password resets. [Public URL settings](../reference/configuration.md#public-application-url)
Accounts installs its SQL `UserProvider`. Applications using a different
provider can enable Workspaces and Transfers with Accounts left inactive.
The default link routes are `password.reset` and `email.verify`.

```bash
php laika migrate
php laika accounts:bootstrap admin@example.com
```

For a one-off invitation, pass the address you use to open the application.

```bash
php laika accounts:bootstrap admin@example.com --url=http://localhost/lphp
```

Open the printed setup link to create the first administrator, and treat the
link as a credential. The invitation expires in 24 hours. The command can
replace an expired invitation until the first administrator redeems one.
After setup, administrators can invite members, grant or remove administrator
access, and suspend or reactivate accounts. At least one active administrator
must remain.
Account invitations verify possession of the emailed link. With public
registration enabled, new accounts receive a verification link and can resend
it from their profile.

Accounts, role assignments, and invitations record `created_at` as Unix
seconds. Renewing an expired first-administrator invitation keeps its
original creation time.

| Method and path | Fields or purpose |
|---|---|
| `GET /accounts/csrf` | Fetch a CSRF token for a cookie-based client |
| `POST /accounts/sign-in` | `email`, `password`. Returns 202 when a factor is required |
| `GET /accounts/challenge` | Open the two-factor form during a pending sign-in |
| `POST /accounts/challenge` | `code`, either TOTP or a recovery code |
| `GET /auth/{provider}` | Start sign-in with a configured OAuth provider |
| `GET/POST /auth/{provider}/callback` | Finish the provider callback and prompt for two-factor authentication when required |
| `POST /accounts/register` | `email`, `first_name`, optional `middle_name` and `last_name`, and `password`. Requires public registration |
| `GET/POST /accounts/accept` | The link opens a form. Submit `token`, `first_name`, optional `middle_name` and `last_name`, and `password` |
| `POST /accounts/password/forgot` | `email` |
| `GET/POST /accounts/password/reset` | The link opens a form. Submit `token` and `password` |
| `GET/POST /accounts/email/verify` | The link opens a confirmation form. Submit `token` |
| `GET/PATCH /accounts/me` | Read the profile or update any of `first_name`, `middle_name`, and `last_name` |
| `POST /accounts/me/sign-out` | End the current session |
| `POST /accounts/me/password` | `current_password`, new `password`, and `code` when TOTP is enabled |
| `POST /accounts/me/email/send` | Resend verification for the current account |
| `POST /accounts/me/totp/begin` | `current_password`. Returns the enrollment QR, secret and URI |
| `POST /accounts/me/totp/confirm` | `current_password`, `code`. Returns recovery codes once |
| `POST /accounts/me/totp/recovery` or `/totp/disable` under `/accounts/me` | `current_password` and a factor code if enrolled |
| `GET /accounts/admin` | Administrator listing, up to 100 accounts from `?offset=0` |
| `POST /accounts/admin/invite` | `email`. Sends a member invitation |
| `POST /accounts/admin/{id}/promote` or `/accounts/admin/{id}/demote` | Change administrator access using `current_password` and a factor code if enrolled |
| `POST /accounts/admin/{id}/suspend` or `/accounts/admin/{id}/reactivate` | Set account access using `current_password` and a factor code if enrolled |

Use the current cookie jar for consecutive browser requests. Send the
`X-CSRF-Token` header or the `_token` form field on state changes, and
refresh the token after sign-in and sign-out. Account API responses are JSON.
The browser challenge form redirects to the requested local page after sign-in.
New passwords accept 12 to 72 bytes. TOTP secrets are encrypted with
`APP_KEY` at rest. Store returned recovery codes securely.

`first_name` is required. Each name field accepts up to 120 characters.
Omitted fields stay as they are on a profile update. Send an empty value or
JSON `null` to clear an optional field. Profile and administrator responses
include the individual fields and a combined display `name`. A request that
supplies only the legacy `name` field saves the whole value in `first_name`
and clears the optional fields.

Changing or resetting a password, changing administrator access, or
suspending an account invalidates its existing browser sessions, pending
two-factor challenges, and password reset links. Reactivated accounts sign
in again.

Configure `auth.social.providers` to enable sign-in with an OAuth provider.
An existing account can link on its first sign-in when both Accounts and the
provider have verified the same email address. Later sign-ins use the stored
provider identity. Set `auth.social.register` to allow new members to join with
a provider-verified email address. Those accounts start without a password and
can set one through password reset. [OAuth configuration](../reference/auth.md#signing-in-with-google-microsoft-apple-github-or-facebook)

### Database-managed account roles

Run `php laika migrate` with Accounts enabled. The migration adds
`starter_account_role_definitions` with `role` and `access` columns. Each
account assignment remains a row in `starter_account_roles`.

Save the access map in a JSON file. This example assumes a module declares
the four `support` capabilities.

```json
{
  "support": {
    "create": true,
    "read": true,
    "update": true,
    "delete": false
  }
}
```

```bash
php laika accounts:role:set support support-access.json
php laika accounts:role:grant ada@example.com support
php laika accounts:role:list
php laika accounts:role:revoke ada@example.com support
```

The set command accepts nested objects with boolean capability values.
Every capability in the file must be declared by an enabled module. A
`true` value grants that capability. A `false` value leaves it ungranted by
this role. Grants from all assigned roles are combined. Routes still check
capabilities such as `support.read` through `can`.

Run `accounts:role:set` again to update the role for every assigned account.
The updated grants apply on the next authenticated request. A file containing
`{}` clears the role's grants. Granting or revoking an assignment requires the
affected account to sign in again. Code-defined role names such as
`accounts.admin` are reserved and their permissions are set in `module.php`.

## Workspaces

```php
<?php

// config/Workspaces.php
return ['enabled' => true];
```

Inject `App\Engine\Workspaces\Workspaces` to use the service. Set `'routes' => false`
to use it without publishing its HTTP endpoints. Workspaces accepts either
Accounts or your application's `UserProvider`.
Invitations are bound to an identity's `email` attribute and require
`email_verified` to be `true`. The workspace creator becomes its owner.
Owners manage membership. Editors can read and write records and start
transfers. Viewers can read records.

| Method and path | Purpose |
|---|---|
| `GET/POST /workspaces` | List your memberships or create a workspace with `name` |
| `GET /workspaces/{workspace}` | Read one workspace and your role |
| `POST /workspaces/{workspace}/switch`, `GET /workspaces/current` | Save or read a verified selection in the session |
| `GET /workspaces/{workspace}/members` | List members as an owner |
| `POST /workspaces/{workspace}/invitations` | Send `email` and `role` as an owner and obtain a 24-hour token to share |
| `POST /workspaces/accept` | Join using `token` as the signed-in invitee |
| `PATCH/DELETE /workspaces/{workspace}/members/{user}` | Set `role` or remove a viewer or editor |
| `GET/PUT /workspaces/{workspace}/records/{record}` | Read or save a scoped record. Writes send `value` |
| `GET /workspaces/{workspace}/records/{record}/audit` | Read scoped history as an owner with workflows enabled |

Use `workspace.editor` and `workspace.viewer` when inviting or changing a
member. An active workspace in the session is a UI preference. Every
request checks the targeted workspace and current membership again.

### Scope application data

Add a `workspace_id` column to each workspace-owned table and include it in
unique constraints such as `(workspace_id, id)`. Resolve membership and the
operation's capability before reaching workspace-owned data. The included
module provides `Workspaces::within()` for requests and
`Workspaces::forJob()` for queued work. The latter reloads the account and
membership from the supplied user provider. Pass user and workspace IDs in
job payloads.

```php
return $workspaces->within($identity, $workspaceId, 'workspace.read',
    static fn (TenantScope $scope) => $scope->table($db, 'invoices')
        ->where('id', $invoiceId)
        ->first(),
);
```

`TenantScope::row()` sets `workspace_id` for inserts.
`TenantScope::cache()` namespaces cache access and `TenantScope::path()`
prefixes a relative path under `workspaces/<id>/`. Wrap any OR conditions in
a query group so the workspace predicate applies to all branches. Apply the
same ownership filter to joins and SQL that you write directly. The engine
context serves the duration of the operation and restores the previous
scope even when a request or worker throws.

With `WORKFLOWS_ENABLED=true`, writes to the included records produce
workspace-scoped audit history. A write with `Idempotency-Key` uses the
workspace and actor in its replay scope. Use `TenantScope::auditId()` and
`TenantScope::idempotencyScope()` when wiring those services into your own
handlers.

## Transfers

```php
<?php

// config/Transfers.php
return [
    'enabled' => true,
    'disk' => 'local',
    'queue' => null, // use the configured default queue
    'download_ttl' => 86400,
    'pending_ttl' => 604800,
    'allow_authenticated' => false,
];
```

Set `WORKFLOWS_ENABLED=true` and migrate the default connection. For
asynchronous processing, use a durable queue such as `QUEUE_STORE=database`.
Relay outbox jobs regularly and run a worker for the configured queue.

```bash
php laika migrate
php laika outbox:relay
php laika queue:work
php laika transfers:prune --limit=100
```

Use a private storage disk shared by web nodes and workers when they run on
different machines. The built-in handlers limit uploads and output to 100 MiB.
Set PHP's upload and POST limits, the web server's body limit, and
`MAX_REQUEST_BYTES` consistently for larger uploads.

| Method and path | Purpose |
|---|---|
| `GET /transfers/catalog` | List available import and export types. Pass `?workspace=<id>` for workspace types |
| `GET /transfers` | List your transfers. Supports `?workspace=<id>` and `offset` |
| `POST /transfers/imports/{type}` | Multipart `file` and optional `workspace`. Returns a queued ID |
| `POST /transfers/exports/{type}` | Optional `workspace`. Returns a queued ID |
| `GET /transfers/{id}` | Status and import progress |
| `GET /transfers/{id}/download` | Stream a completed export before expiry |
| `GET /transfers/{id}/rejections` | Stream a completed import's rejection report before expiry |

With Workspaces enabled, use the built-in `workspace-records` type with an
`id,value` CSV. Editors and owners can start transfers. Reading progress
or a file requires the original requester and current access to that
workspace. Files are downloaded through the authenticated endpoint. The
worker also reloads the owner and checks current permissions before
processing.

Workspace exports require both `workspace.transfers` and `workspace.read`
when requested, when generated, and when downloaded.

For application-specific types, define `imports` and `exports` maps in
`config/Transfers.php`. Map each name to `['scope' => 'account', 'handler'
=> YourClass::class]` or use `'workspace'` for tenant data. Import handlers
implement `App\Engine\Workflow\CsvImport`. Export handlers implement
`App\Engine\Transfers\CsvExport` and yield a header followed by CSV rows.
Use the supplied identity and tenant scope to authorize and filter records
in those handlers. Account-scoped transfers require `transfers.use`.
Assign the supplied `transfers.user` role through your provider or set
`allow_authenticated` to allow all authenticated accounts to use the
account-scoped handlers you registered.

Transfer history records `uploading`, `queued`, `ready`, `blocked`, or `expired`. A failed
attempt can record an error and remain queued while the worker's retry
policy applies. Files and rejection data are removed by `transfers:prune`
after expiry, while the transfer summary remains. Schedule that command
according to your retention needs.

## Notifications

Enable Notifications and run `php laika migrate`. The inbox uses the
default SQL connection and the application's signed-in identity. It works
with Accounts or another user provider. Build your inbox and unread badge
in your own templates and load their data from these JSON endpoints.

| Method and path | Purpose |
|---|---|
| `GET /notifications` | Return `notifications`, `unread_count`, and `next_offset`. Results are newest first. Pass the returned offset as `?offset=...` to load the next page. |
| `GET /notifications/unread-count` | Return `unread_count` for an inbox badge. |
| `GET /notifications/{id}` | Return one notification with its title, message, timestamps, and optional action URL. |
| `POST /notifications/{id}/read` | Mark one notification as read and return `{"read":true}`. Repeating the request is safe. |
| `POST /notifications/read-all` | Mark the current user's unread notifications as read and return the number of rows in `updated`. |

Send `Accept: application/json` to request JSON error responses. Clients
using session cookies send a CSRF token on POST requests. Set
`page_size` in `config/Notifications.php` to an integer from 1 to 100.
The default is 20.

With Transfers enabled, a completed CSV export sends a notification to
the requester in the same transaction that marks the export ready. The
notification links to the authorized download endpoint. Each export has
a stable notification key, so retrying the job keeps one inbox entry.

Modules can inject `App\Engine\Notifications\Notifications` when they
declare a dependency on Notifications. To send a message, pass the
recipient's identity ID, a plain-text title and message, and optionally a
named local route. Use a stable, namespaced key when an operation can retry.

```php
$inbox->send(
    $recipientId,
    'Your report is ready',
    'Open the report to view its results.',
    route: 'reports.show',
    parameters: ['id' => $reportId],
    dedupeKey: 'reports.ready:' . $reportId,
);
```

## Disable a feature

Run `php laika module:disable Accounts` or substitute the relevant module ID.
Drain queued work before disabling a feature. The next boot skips its routes and services. Clean up transfer files before removing Transfers and retain
or archive application data as appropriate. Run any intended migration
rollback while its module and migration files are still active. Refresh
cached config and module discovery after removal.
