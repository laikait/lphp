<?php

declare(strict_types=1);

namespace App\Tests\Feature;

use App\Engine\Core\Application;
use App\Engine\Database\Connection;
use App\Engine\Database\ConnectionManager;
use App\Engine\Http\HttpException;
use App\Engine\Http\Request;
use App\Engine\Http\Response;
use App\Engine\Outbox\Outbox;
use App\Engine\Queue\JobOutcome;
use App\Engine\Queue\Worker;
use App\Engine\Queue\WorkerOptions;
use App\Engine\Schema\Field;
use App\Engine\Schema\Schema;
use App\Engine\Storage\Storage;
use App\Engine\Workflow\AuditHistory;
use App\Engine\Workflow\CsvImport;
use App\Engine\Workflow\CsvImports;
use App\Engine\Workflow\Idempotency;
use App\Engine\Workflow\OptimisticLock;
use App\Engine\Workflow\StaleWrite;
use App\Engine\Workflow\WebhookInbox;
use App\Tests\Fixtures\Queue\RecordingJob;
use App\Tests\Support\TestCase;

final class WorkflowSliceTest extends TestCase
{
    private Application $app;

    private Connection $db;

    protected function setUp(): void
    {
        InvoiceCsvImport::$failOnce = false;
        $this->app = $this->shippedApplication([
            'database' => ['connections' => ['default' => ['dsn' => 'sqlite::memory:']]],
            'queue' => ['store' => 'database'],
            'security' => ['webhooks' => ['fixture' => ['format' => 'hmac', 'secret' => 'fixture-secret']]],
            'storage' => ['disks' => ['imports' => ['driver' => 'memory']]],
            'workflows' => ['enabled' => true],
        ])->boot();
        $this->migrate($this->app);
        $this->db = $this->app->container()->get(ConnectionManager::class)->connection();
        $this->db->execute('CREATE TABLE invoices (id INTEGER PRIMARY KEY, version INTEGER NOT NULL, title TEXT NOT NULL)');
    }

    public function test_idempotent_writes_replay_the_result_and_reject_a_changed_request(): void
    {
        $idempotency = $this->app->container()->get(Idempotency::class);
        $request = self::invoiceRequest('original');
        $write = static function (Connection $db): Response {
            $db->table('invoices')->insert(['id' => 1, 'version' => 0, 'title' => 'Original']);

            return new Response('saved', 201, ['Location' => '/invoices/1']);
        };

        self::assertSame(201, $idempotency->run($this->db, $request, 'tenant:1:user:2', $write)->status());
        $replay = $idempotency->run($this->db, $request, 'tenant:1:user:2', $write);
        self::assertSame('saved', $replay->body());
        self::assertSame('/invoices/1', $replay->header('Location'));
        self::assertSame('true', $replay->header('Idempotency-Replayed'));
        self::assertSame(1, $this->db->table('invoices')->count());

        try {
            $idempotency->run($this->db, self::invoiceRequest('changed'), 'tenant:1:user:2', $write);
            self::fail('A changed payload cannot reuse its caller’s key.');
        } catch (HttpException $conflict) {
            self::assertSame(409, $conflict->status());
        }

        $other = $idempotency->run($this->db, $request, 'tenant:2:user:2', static fn(): Response => new Response('another tenant'));
        self::assertSame('another tenant', $other->body());
    }

    public function test_an_aborted_idempotent_write_releases_the_key_and_rolls_back_the_change(): void
    {
        $service = $this->app->container()->get(Idempotency::class);
        $request = self::invoiceRequest('original');

        try {
            $service->run($this->db, $request, 'actor:1', static function (Connection $db): Response {
                $db->table('invoices')->insert(['id' => 1, 'version' => 0, 'title' => 'cancelled']);

                throw new \RuntimeException('aborted');
            });
        } catch (\RuntimeException $error) {
            self::assertSame('aborted', $error->getMessage());
        }

        self::assertSame(0, $this->db->table('invoices')->count());
        self::assertSame('retry', $service->run($this->db, $request, 'actor:1', static fn(): Response => new Response('retry'))->body());
    }

    public function test_a_verified_webhook_is_recorded_once_and_retries_after_a_rollback(): void
    {
        $inbox = $this->app->container()->get(WebhookInbox::class);
        $request = self::webhook();

        try {
            $inbox->accept($this->db, 'fixture', $request, static fn() => throw new \RuntimeException('retry me'));
        } catch (\RuntimeException $error) {
            self::assertSame('retry me', $error->getMessage());
        }

        self::assertSame(0, $this->db->table(WebhookInbox::TABLE)->count());
        self::assertTrue($inbox->accept($this->db, 'fixture', $request, static fn(): RecordingJob => new RecordingJob('webhook')));
        self::assertFalse($inbox->accept($this->db, 'fixture', $request, static fn(): RecordingJob => new RecordingJob('duplicate')));
        self::assertSame(1, $this->db->table(WebhookInbox::TABLE)->count());
        self::assertSame(1, $this->db->table(Outbox::TABLE)->count());
    }

    public function test_audit_history_commits_with_an_update_and_stale_writes_cannot_overwrite_it(): void
    {
        $audit = $this->app->container()->get(AuditHistory::class);
        $lock = $this->app->container()->get(OptimisticLock::class);
        $this->db->table('invoices')->insert(['id' => 1, 'version' => 0, 'title' => 'Draft']);
        $this->db->transaction(static function (Connection $db) use ($audit, $lock): void {
            self::assertSame(1, $lock->update($db, 'invoices', 1, 0, ['title' => 'Approved']));
            $audit->record($db, 'admin:2', 'approve', 'invoice', 1, ['title' => 'Draft'], ['title' => 'Approved', 'password' => 'secret']);
        });

        $this->db->begin();
        $audit->record($this->db, 'admin:2', 'cancel', 'invoice', 1);
        $this->db->rollBack();
        $history = $audit->forEntity($this->db, 'invoice', 1);
        self::assertCount(1, $history);
        self::assertSame('admin:2', $history[0]['actor']);
        self::assertStringContainsString('[redacted]', (string) $history[0]['after_data']);

        try {
            $lock->update($this->db, 'invoices', 1, 0, ['title' => 'Stale']);
            self::fail('The stale edit cannot overwrite the approved invoice.');
        } catch (StaleWrite $conflict) {
            self::assertSame(409, $conflict->status());
        }

        self::assertSame('Approved', $this->db->scalar('SELECT title FROM invoices WHERE id = 1'));
    }

    public function test_a_worker_imports_valid_rows_and_streams_a_rejection_report(): void
    {
        $imports = $this->app->container()->get(CsvImports::class);
        $this->app->container()->get(Storage::class)->disk('imports')->put('invoices.csv', "id,title\n1,One\nbad,Invalid\n2,\"Two, quoted\"\n");
        $id = $imports->start($this->db, 'imports', 'invoices.csv', InvoiceCsvImport::class);
        self::assertSame(0, $imports->status($this->db, $id)['processed'] ?? null);
        self::assertSame(1, $this->app->container()->get(Outbox::class)->relay($this->db));
        self::assertSame(JobOutcome::Completed, $this->app->container()->get(Worker::class)->runOnce(new WorkerOptions()));
        $progress = $imports->status($this->db, $id);
        self::assertNotNull($progress);
        self::assertSame([3, 2, 1], [$progress['processed'], $progress['accepted'], $progress['rejected']]);
        self::assertNotNull($progress['completed_at']);
        self::assertSame(2, $this->db->table('invoices')->count());
        self::assertSame('attachment; filename="csv-rejections.csv"', $imports->report($this->db, $id)->header('Content-Disposition'));

        $report = \fopen('php://memory', 'w+');
        self::assertIsResource($report);

        try {
            $imports->writeReport($this->db, $id, $report);
            \rewind($report);
            self::assertSame(['row', 'errors'], \fgetcsv($report, escape: ''));
            $rejection = \fgetcsv($report, escape: '');
            self::assertIsArray($rejection);
            self::assertSame('3', $rejection[0]);
            self::assertStringContainsString('id', (string) $rejection[1]);
        } finally {
            \fclose($report);
        }
    }

    public function test_csv_worker_retry_resumes_after_the_last_committed_row(): void
    {
        InvoiceCsvImport::$failOnce = true;
        $imports = $this->app->container()->get(CsvImports::class);
        $this->app->container()->get(Storage::class)->disk('imports')->put('resume.csv', "id,title\n1,One\n2,Two\n");
        $id = $imports->start($this->db, 'imports', 'resume.csv', InvoiceCsvImport::class);
        $this->app->container()->get(Outbox::class)->relay($this->db);
        $worker = $this->app->container()->get(Worker::class);

        self::assertSame(JobOutcome::Released, $worker->runOnce(new WorkerOptions()));
        self::assertSame(1, $imports->status($this->db, $id)['processed'] ?? null);
        self::assertSame(1, $this->db->table('invoices')->count());

        $this->db->table('jobs')->updateAll(['available_at' => \time()]);
        self::assertSame(JobOutcome::Completed, $worker->runOnce(new WorkerOptions()));
        self::assertSame(2, $imports->status($this->db, $id)['accepted'] ?? null);
        self::assertSame(2, $this->db->table('invoices')->count());
    }

    private static function invoiceRequest(string $title): Request
    {
        return Request::create('POST', '/invoices', [
            'headers' => ['Idempotency-Key' => 'request-1', 'Content-Type' => 'application/json'],
            'body' => \json_encode(['title' => $title], \JSON_THROW_ON_ERROR),
        ]);
    }

    private static function webhook(): Request
    {
        $body = '{"event":"created"}';

        return Request::create('POST', '/webhooks/fixture', [
            'headers' => ['X-Signature' => \hash_hmac('sha256', $body, 'fixture-secret')],
            'body' => $body,
        ]);
    }
}

final class InvoiceCsvImport implements CsvImport
{
    public static bool $failOnce = false;

    public function schema(): Schema
    {
        return Schema::of('InvoiceCsv', Field::int('id')->required(), Field::string('title')->required());
    }

    public function import(Connection $db, array $row): void
    {
        $db->table('invoices')->insert([...$row, 'version' => 0]);

        if ($row['id'] === 2 && self::$failOnce) {
            self::$failOnce = false;

            throw new \RuntimeException('The database write must be rolled back before retry.');
        }
    }
}
