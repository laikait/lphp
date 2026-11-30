# Accounts, Workspaces, and Transfers

These three starters live under `modules/`. Each is opt-in, so a fresh
installation works without their routes, tables, or services. Enable each
starter through a PHP file with the matching capitalized name in `config/`.
The existing `modules.disabled` setting takes precedence.

The starters use the default SQL connection. Configure `DB_DSN` or
`config/database.php` and run `php laika migrate` after enabling them.
If the application uses a config or discovery cache, run `php laika cache:clear`
after deployment and rebuild those caches as usual. Use `php laika module:list`
and `php laika route:list` to confirm what is active.

## Accounts

```php
<?php

// config/Accounts.php
return [
    'enabled' => true,
    'public_registration' => false,
];
```

Set `APP_URL` to the application's public URL and set `APP_KEY`. Configure mail
delivery for invitations, registration verification, and password resets.
Accounts installs its SQL `UserProvider`. Applications using a different
provider can enable Workspaces and Transfers with Accounts left inactive.
The default link routes are `password.reset` and `email.verify`.

```bash
php laika migrate
php laika accounts:bootstrap admin@example.com
```

Open the printed setup link to create the first administrator, and treat the
link as a credential. The invitation expires in 24 hours. The command can
replace an expired invitation until the first administrator redeems one.
After setup, administrators can invite members and promote existing accounts.
Account invitations verify possession of the emailed link. With public
registration enabled, new accounts receive a verification link and can resend
it from their profile.

| Method and path | Fields or purpose |
|---|---|
| `GET /accounts/csrf` | Fetch a CSRF token for a cookie-based client |
| `POST /accounts/sign-in` | `email`, `password`. Returns 202 when a factor is required |
| `POST /accounts/challenge` | `code`, either TOTP or a recovery code |
| `POST /accounts/register` | `email`, `name`, `password`. Requires public registration |
| `GET/POST /accounts/accept` | The link opens a form. Submit `token`, `name`, and `password` |
| `POST /accounts/password/forgot` | `email` |
| `GET/POST /accounts/password/reset` | The link opens a form. Submit `token` and `password` |
| `GET/POST /accounts/email/verify` | The link opens a confirmation form. Submit `token` |
| `GET/PATCH /accounts/me` | Read the profile or update `name` |
| `POST /accounts/me/sign-out` | End the current session |
| `POST /accounts/me/password` | `current_password`, new `password`, and `code` when TOTP is enabled |
| `POST /accounts/me/email/send` | Resend verification for the current account |
| `POST /accounts/me/totp/begin` | `current_password`. Returns the enrollment QR, secret and URI |
| `POST /accounts/me/totp/confirm` | `current_password`, `code`. Returns recovery codes once |
| `POST /accounts/me/totp/recovery` or `/totp/disable` under `/accounts/me` | `current_password` and a factor code if enrolled |
| `GET /accounts/admin` | Administrator listing, up to 100 accounts from `?offset=0` |
| `POST /accounts/admin/invite` | `email`. Sends a member invitation |
| `POST /accounts/admin/{id}/promote` | `current_password` and a factor code if enrolled |

Use the current cookie jar for consecutive browser requests. Send the
`X-CSRF-Token` header or the `_token` form field on state changes, and
refresh the token after sign-in and sign-out. Account API responses are JSON.
New passwords accept 12 to 72 bytes. TOTP secrets are encrypted with
`APP_KEY` at rest. Store returned recovery codes securely.

## Workspaces

```php
<?php

// config/Workspaces.php
return ['enabled' => true];
```

Workspaces works with either Accounts or your application's `UserProvider`.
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

For application-specific types, define `imports` and `exports` maps in
`config/Transfers.php`. Map each name to `['scope' => 'account', 'handler'
=> YourClass::class]` or use `'workspace'` for tenant data. Import handlers
implement `App\Engine\Workflow\CsvImport`. Export handlers implement
`App\Modules\Transfers\CsvExport` and yield a header followed by CSV rows.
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

## Disable or remove a starter

Set its config `enabled` value to `false` to stop registering its routes and
services. Shut down or drain queued work owned by the module before removing
its directory. Clean up transfer files before removing Transfers and retain
or archive application data as appropriate. Run any intended migration
rollback while its module and migration files are still active. Refresh
cached config and module discovery after removal.
