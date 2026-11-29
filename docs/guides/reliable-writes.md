# Reliable writes and webhooks

Enable `WORKFLOWS_ENABLED=true` and run `php laika migrate` on each connection
that will use these tables. This also enables the [outbox](../reference/queue.md#transactional-outbox).
Optimistic locking only needs a version column on your application's table.

## API idempotency

Inject `App\Engine\Workflow\Idempotency` into a route handler. After
authentication and authorization, scope the operation to the authenticated
identity and any tenant it belongs to. The client sends `Idempotency-Key`
with the original request and reuses it for retries.

```php
return $idempotency->run($db, $request, $callerScope, function (Connection $db) use ($invoice): Response {
    $db->table('invoices')->insert($invoice);

    return new JsonResponse(['id' => $invoice['id']], 201, ['Location' => '/invoices/' . $invoice['id']]);
});
```

Use the supplied connection for all writes in the callback. The write and its
response commit together. Throw an exception to roll both back. Record external
work through the outbox so the callback can be retried after a database conflict.

A matching retry returns the same status and body with `Idempotency-Replayed: true`.
A different payload for the same key and scope returns 409. The default
retention is one day. Supply `ttl:` in seconds to change it, and call
`prune($db)` periodically to remove expired records. Responses must be buffered
and cookie-free, and are limited to 32 KiB. The replay keeps `Content-Type`,
`Location` and `ETag`. Keep secrets out of response bodies stored for replay.

## Webhook inbox

Configure the source as described in [Security](../reference/security.md).
An inbox endpoint uses the same signature verification. The inbox records a
receipt and stages the handler job in the same transaction.

```php
$inbox->accept(
    $db,
    'stripe',
    $request,
    static fn (Webhook $event): Job => new HandleStripeEvent($event->id, $event->payload),
    queue: 'billing',
);

return new Response('', 200);
```

Return success after `accept()` returns. It returns false for a signed duplicate.
For Stripe and Standard Webhooks, deduplication uses the signed event ID.
For body-only signatures it uses a hash of the signed body. Each configured
source has its own receipt namespace. Schedule the outbox relay and a worker
for the destination queue.

## Audit history and optimistic locking

Add a non-null integer `version` column with default 0. Load it with the record
and have the client send the version it edited. Inject
`App\Engine\Workflow\OptimisticLock` and `App\Engine\Workflow\AuditHistory`.

```php
$next = $db->transaction(function (Connection $db) use ($id, $expected, $changes, $before, $actor, $lock, $audit): int {
    $next = $lock->update($db, 'invoices', $id, $expected, $changes);
    $audit->record($db, $actor, 'update', 'invoice', $id, before: $before, after: $changes);

    return $next;
});
```

The conditional update increments the version and throws `StaleWrite` if the
record changed or disappeared. The HTTP kernel renders that exception as 409.
Use a unique record key and apply authorization and tenant checks before the
write. Edit paths for the same record must all participate in versioning.

Choose which fields to retain. Audit history applies the same secret redaction
as [logging](../reference/logging.md). Call `forEntity($db, 'invoice', $id)` to
fetch the latest entries. If record IDs are tenant-local, include the tenant in
the entity identifier for both writing and viewing history.
