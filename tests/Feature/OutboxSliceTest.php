<?php

declare(strict_types=1);

namespace App\Tests\Feature;

use App\Engine\Cli\CommandDispatcher;
use App\Engine\Cli\CommandRegistry;
use App\Engine\Cli\ConsoleKernel;
use App\Engine\Cli\Output;
use App\Engine\Core\Application;
use App\Engine\Core\ExecutionContext;
use App\Engine\Database\Connection;
use App\Engine\Database\ConnectionManager;
use App\Engine\Error\ErrorHandler;
use App\Engine\Hook\HookEngine;
use App\Engine\Migration\Migrator;
use App\Engine\Outbox\Outbox;
use App\Engine\Outbox\OutboxException;
use App\Engine\Queue\JobOutcome;
use App\Engine\Queue\Queue;
use App\Engine\Queue\QueueException;
use App\Engine\Queue\Stores\DatabaseStore;
use App\Engine\Queue\Worker;
use App\Engine\Queue\WorkerOptions;
use App\Engine\Security\Signer;
use App\Tests\Fixtures\Queue\FailingJob;
use App\Tests\Fixtures\Queue\RecordingJob;
use App\Tests\Support\TestCase;

final class OutboxSliceTest extends TestCase
{
    protected function setUp(): void
    {
        RecordingJob::reset();
        FailingJob::reset();
    }

    private function app(string $store = 'database', bool $separateQueue = false): Application
    {
        $app = $this->shippedApplication([
            'outbox' => ['enabled' => true],
            'security' => ['key' => Signer::generate()],
            'database' => [
                'default' => 'default',
                'connections' => ['default' => ['dsn' => 'sqlite::memory:'], 'delivery' => ['dsn' => 'sqlite::memory:']],
            ],
            'queue' => ['store' => $store, 'connection' => $separateQueue ? 'delivery' : 'default'],
        ])->boot();

        $this->migrate($app);

        return $app;
    }

    private function connection(Application $app): Connection
    {
        return $app->container()->get(ConnectionManager::class)->connection();
    }

    public function test_a_committed_job_is_relayed_through_the_console_and_runs_on_its_queue(): void
    {
        $app = $this->app();
        $db = $this->connection($app);
        $db->execute('CREATE TABLE invoices (id INTEGER, paid INTEGER)');
        $db->table('invoices')->insert(['id' => 1, 'paid' => 0]);
        $outbox = $app->container()->get(Outbox::class);
        $id = $db->transaction(static function (Connection $db) use ($outbox): string {
            $db->table('invoices')->where('id', 1)->update(['paid' => 1]);

            return $outbox->record($db, new RecordingJob('paid'), queue: 'billing');
        });

        self::assertSame(0, $app->container()->get(Queue::class)->pending('billing'));
        self::assertSame([], RecordingJob::$ran);
        self::assertSame(0, $this->console($app, 'outbox:relay', '--limit=1')[0]);
        self::assertSame(1, (int) $db->scalar('SELECT paid FROM invoices WHERE id = 1'));
        self::assertSame(0, $db->table(Outbox::TABLE)->count());
        self::assertSame(0, $outbox->relay($db));
        $queued = $db->table('jobs')->where('id', $id)->first();
        self::assertNotNull($queued);
        self::assertSame(0, (int) $queued['attempts']);
        self::assertSame(JobOutcome::Completed, $app->container()->get(Worker::class)->runOnce(new WorkerOptions(queue: 'billing')));
        self::assertSame(['paid'], RecordingJob::$ran);
    }

    public function test_an_outer_rollback_discards_the_job_even_after_a_savepoint_is_released(): void
    {
        $app = $this->app();
        $db = $this->connection($app);
        $outbox = $app->container()->get(Outbox::class);

        $db->begin();
        $db->transaction(static fn(Connection $db): string => $outbox->record($db, new RecordingJob('cancelled')));
        self::assertSame(1, $db->table(Outbox::TABLE)->count());
        $db->rollBack();

        self::assertSame(0, $db->table(Outbox::TABLE)->count());
        self::assertSame(0, $outbox->relay($db));
    }

    public function test_recording_requires_a_transaction(): void
    {
        $app = $this->app();
        $this->expectException(OutboxException::class);
        $this->expectExceptionMessage('inside the transaction');

        $app->container()->get(Outbox::class)->record($this->connection($app), new RecordingJob());
    }

    public function test_relay_respects_the_batch_limit_and_delay(): void
    {
        $app = $this->app();
        $db = $this->connection($app);
        $outbox = $app->container()->get(Outbox::class);
        $delayed = $db->transaction(static function (Connection $db) use ($outbox): string {
            $outbox->record($db, new RecordingJob('first'), queue: 'billing');
            $outbox->record($db, new RecordingJob('second'), queue: 'reports');

            return $outbox->record($db, new RecordingJob('later'), delay: 3600);
        });

        self::assertSame(0, $this->console($app, 'outbox:relay', '--limit=1')[0]);
        self::assertSame(1, $db->table('jobs')->count());
        self::assertSame(1, $outbox->relay($db));
        self::assertSame(2, $db->table('jobs')->count());
        self::assertSame(1, $db->table(Outbox::TABLE)->where('id', $delayed)->count());
    }

    public function test_a_failed_handoff_records_the_error_and_can_be_retried_by_id(): void
    {
        $app = $this->app();
        $db = $this->connection($app);
        $outbox = $app->container()->get(Outbox::class);
        $id = $db->transaction(static fn(Connection $db): string => $outbox->record($db, new RecordingJob()));
        $db->tables()->drop('jobs');

        try {
            $outbox->relay($db);
            self::fail('The queue table is missing.');
        } catch (QueueException $error) {
            self::assertStringContainsString('queue table "jobs"', $error->getMessage());
        }

        $message = $db->table(Outbox::TABLE)->where('id', $id)->first();
        self::assertNotNull($message);
        self::assertNull($message['reservation']);
        self::assertSame(1, (int) $message['attempts']);
        self::assertSame(1, $outbox->status($db)['pending']);
        self::assertSame(QueueException::class, $outbox->status($db)['recent_errors'][0]['error']);
        [$status, $output] = $this->console($app, 'outbox:status');
        self::assertSame(0, $status);
        self::assertStringContainsString($id, $output);

        (new \App\Engine\Queue\QueueTableMigration())->up($db->tables());
        (new \App\Engine\Queue\QueueReservationMigration('jobs'))->up($db->tables());
        (new \App\Engine\Queue\QueueTraceMigration('jobs'))->up($db->tables());
        self::assertSame(0, $this->console($app, 'outbox:retry', $id)[0]);
        self::assertFalse($outbox->retry($db, $id));
        self::assertSame(1, $db->table('jobs')->count());
        self::assertSame(0, $outbox->status($db)['pending']);
    }

    public function test_a_retry_recognizes_a_job_already_inserted_on_another_connection(): void
    {
        $app = $this->app(separateQueue: true);
        $db = $this->connection($app);
        $destination = $app->container()->get(ConnectionManager::class)->connection('delivery');
        $app->container()->get(Migrator::class)->migrate('delivery');
        $outbox = $app->container()->get(Outbox::class);
        $id = $db->transaction(static fn(Connection $db): string => $outbox->record($db, new RecordingJob()));
        $message = $db->table(Outbox::TABLE)->where('id', $id)->first();
        self::assertNotNull($message);
        $destination->table(DatabaseStore::DEFAULT_TABLE)->insert($message);

        self::assertSame(1, $outbox->relay($db));
        self::assertSame(0, $db->table(Outbox::TABLE)->count());
        self::assertSame(1, $destination->table(DatabaseStore::DEFAULT_TABLE)->count());
    }

    public function test_a_failed_inline_delivery_is_retained_for_retry(): void
    {
        $app = $this->app('sync');
        $db = $this->connection($app);
        $outbox = $app->container()->get(Outbox::class);
        $id = $db->transaction(static fn(Connection $db): string => $outbox->record($db, new FailingJob()));

        try {
            $outbox->relay($db);
            self::fail('The inline job throws.');
        } catch (OutboxException $error) {
            self::assertStringContainsString($id, $error->getMessage());
        }

        self::assertSame(1, FailingJob::$attempts);
        self::assertSame(1, $db->table(Outbox::TABLE)->count());
        self::assertSame(0, $outbox->relay($db), 'the failed job is delayed before trying again');
    }

    /** @return array{int, string} */
    private function console(Application $app, string ...$arguments): array
    {
        $container = $app->container();
        $stream = \fopen('php://memory', 'r+');
        self::assertIsResource($stream);

        try {
            $status = (new ConsoleKernel(
                $container->get(CommandRegistry::class),
                $container->get(CommandDispatcher::class),
                $container->get(HookEngine::class),
                $container->get(ErrorHandler::class),
                new Output($stream, $stream),
            ))->handle(ExecutionContext::cli(\array_values(['laika', ...$arguments])));
            \rewind($stream);

            return [$status, (string) \stream_get_contents($stream)];
        } finally {
            \fclose($stream);
        }
    }
}
