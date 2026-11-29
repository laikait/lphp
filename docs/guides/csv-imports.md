# Background CSV imports

Enable `WORKFLOWS_ENABLED=true` and run `php laika migrate` on the import
connection. Schedule the [outbox relay](../reference/queue.md#transactional-outbox)
and run a worker for the import queue. Store uploaded files on a disk available
to those processes, and keep the source unchanged until the import completes.
For large files, set the import worker's `--timeout` to cover a typical full
import on your deployment. The queue defaults to 60 seconds per reservation.

## Register a handler

Implement `App\Engine\Workflow\CsvImport` in the module. Its schema validates
and converts cells. The write method receives the same connection that saves
progress, so an interrupted row can safely be retried.

```php
final class ContactImport implements CsvImport
{
    public function schema(): Schema
    {
        return Schema::of('Contact', Field::string('name')->required(), Field::string('email')->required());
    }

    public function import(Connection $db, array $row): void
    {
        $db->table('contacts')->insert($row);
    }
}
```

Inject `App\Engine\Workflow\CsvImports`. Pass the named disk, source path and
the handler class selected by the module. The start call returns the import ID.

```php
$id = $imports->start($db, 'imports', $path, ContactImport::class, queue: 'imports');
```

The worker accepts comma-separated UTF-8 files up to 100 MiB with a header row.
Header names must be unique. It records schema errors per row and continues.
For large files, choose a disk with streaming reads such as a local disk
available to the worker.
A handler exception rolls back that row and follows the queue's retry policy.
On retry the worker checks the source fingerprint and skips committed rows.

## Show progress and download rejections

Store the import ID with the application record that owns it. Apply the same
authorization rule before showing status or exporting a report.

- `$imports->status($db, $id)` returns processed, accepted and rejected counts,
  a completion timestamp, and the class of the last processing error.
- Return `$imports->report($db, $id)` from a download route to stream a CSV
  attachment with record numbers and validation errors. A quoted field that
  spans lines still counts as one record.

Use `php laika queue:failed` for an import whose worker retries have run out.
Fix the cause and retry the queued job to resume at its checkpoint.
