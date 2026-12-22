<?php

declare(strict_types=1);

namespace App\Tests\Unit\Queue;

use App\Engine\Cache\RedisConnection;
use App\Engine\Database\Connection;
use App\Engine\Queue\QueuedJob;
use App\Engine\Queue\QueueReservationMigration;
use App\Engine\Queue\QueueStore;
use App\Engine\Queue\QueueTableMigration;
use App\Engine\Queue\QueueTraceMigration;
use App\Engine\Queue\Stores\DatabaseStore;
use App\Engine\Queue\Stores\FileStore;
use App\Engine\Queue\Stores\MemoryStore;
use App\Engine\Queue\Stores\RedisStore;
use App\Tests\Support\TestCase;
use App\Tests\Support\TestDatabases;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What it means to be a queue, asserted against every store there is.
 *
 * The same device as the cache's conformance suite, and it matters more here.
 * The interesting disagreements between queue backends are not in push and pop:
 * they are in whether a job is handed to two workers at once, whether a delayed
 * job can be reserved early, whether an abandoned reservation ever comes back,
 * and whether attempts count the try in progress. Every one of those is a
 * question that looks fine in development and bills a customer twice in
 * production.
 *
 * A database or Redis store added later becomes conformant by appearing in one
 * provider here and passing without a line of this file changing.
 */
final class StoreConformanceTest extends TestCase
{
    /** Its own name, so a server's real jobs table is never touched. */
    private const TABLE = 'laika_test_jobs';

    /** @var list<string> */
    private static array $directories = [];

    /** @var list<Connection> */
    private static array $connections = [];

    /** @var list<RedisConnection> */
    private static array $redis = [];

    protected function setUp(): void
    {
        if ($this->dataName() === 'redis' && !\getenv('LPHP_TEST_REDIS_URL')) {
            self::markTestSkipped('Set LPHP_TEST_REDIS_URL to run Redis conformance tests.');
        }
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$directories as $directory) {
            if (!\is_dir($directory)) {
                continue;
            }

            $entries = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );

            foreach ($entries as $entry) {
                if ($entry instanceof \SplFileInfo) {
                    $entry->isDir() ? @\rmdir($entry->getPathname()) : @\unlink($entry->getPathname());
                }
            }

            @\rmdir($directory);
        }

        self::$directories = [];

        foreach (self::$connections as $connection) {
            // A server keeps the table after the test; SQLite in memory does not.
            if ($connection->driver() !== 'sqlite' && $connection->tables()->exists(self::TABLE)) {
                $connection->tables()->drop(self::TABLE);
            }

            $connection->disconnect();
        }

        self::$connections = [];

        // Queue keys never expire, so each run would otherwise leave its jobs
        // behind in the test Redis. Only reached when a run was pointed at one.
        if (\getenv('LPHP_TEST_REDIS_URL')) {
            foreach (self::$redis as $redis) {
                try {
                    foreach ($redis->keys($redis->key('')) as $key) {
                        $redis->command(['DEL', $key]);
                    }
                } catch (\RuntimeException) {
                    // Nothing was written if Redis could not be reached.
                }
            }
        }

        self::$redis = [];
    }

    /** @return array<string, array{\Closure(): QueueStore}> */
    public static function stores(): array
    {
        return [
            'memory' => [static fn(): QueueStore => new MemoryStore()],
            'file' => [static function (): QueueStore {
                $directory = \sys_get_temp_dir() . '/queue-store-' . \bin2hex(\random_bytes(6));
                self::$directories[] = $directory;

                return new FileStore($directory);
            }],
            // Its own prefix per test, so no two runs and no real deployment share keys.
            'redis' => [static function (): QueueStore {
                $redis = new RedisConnection(
                    \getenv('LPHP_TEST_REDIS_URL') ?: 'redis://127.0.0.1:6379',
                    'lphp-contract-' . \bin2hex(\random_bytes(12)),
                );
                self::$redis[] = $redis;

                return new RedisStore($redis);
            }],
            ...self::databaseStores(),
        ];
    }

    /**
     * The database store on every database a run can reach: SQLite always,
     * and each server TestDatabases names. The table comes from the migration
     * `migrate` runs, under a name of its own so a real table is never touched.
     *
     * @return array<string, array{\Closure(): QueueStore}>
     */
    private static function databaseStores(): array
    {
        $stores = [];

        foreach (TestDatabases::available() as $driver => [$config]) {
            $stores['database on ' . $driver] = [static function () use ($config): QueueStore {
                $connection = new Connection($config);
                self::$connections[] = $connection;

                $tables = $connection->tables();
                $migration = new QueueTableMigration(self::TABLE);

                if ($tables->exists(self::TABLE)) {
                    $migration->down($tables);
                }

                $migration->up($tables);
                (new QueueReservationMigration(self::TABLE))->up($tables);
                (new QueueTraceMigration(self::TABLE))->up($tables);

                return new DatabaseStore(static fn(): Connection => $connection, self::TABLE);
            }];
        }

        return $stores;
    }

    private function job(string $id, string $queue = 'default', int $availableAt = 0): QueuedJob
    {
        return new QueuedJob(
            id: $id,
            queue: $queue,
            class: 'App\\Tests\\Fixtures\\Queue\\RecordingJob',
            payload: \serialize(['label' => $id]),
            availableAt: $availableAt === 0 ? \time() : $availableAt,
            createdAt: \time(),
        );
    }

    /** @param \Closure(): QueueStore $make */
    #[DataProvider('stores')]
    public function test_a_stale_worker_cannot_change_a_newer_reservation(\Closure $make): void
    {
        $store = $make();
        $store->push($this->job('stale'));
        $stale = $store->reserve('default', 0);
        $current = $store->reserve('default', 60);

        self::assertNotNull($stale);
        self::assertNotNull($current);
        self::assertFalse($store->acknowledge($stale));
        self::assertFalse($store->release($stale->releasedAfter(0)));
        self::assertFalse($store->fail($stale->failedWith(new \RuntimeException('stale'))));
        self::assertSame([], $store->failed());
        self::assertTrue($store->acknowledge($current));
        self::assertSame(0, $store->size('default'));
    }

    // ---- the basics ---------------------------------------------------------

    /** @param \Closure(): QueueStore $make */
    #[DataProvider('stores')]
    public function test_a_pushed_job_can_be_reserved(\Closure $make): void
    {
        $store = $make();
        $store->push($this->job('a'));

        $reserved = $store->reserve('default', 60);

        self::assertNotNull($reserved);
        self::assertSame('a', $reserved->id);
    }

    /** @param \Closure(): QueueStore $make */
    #[DataProvider('stores')]
    public function test_an_empty_queue_reserves_nothing(\Closure $make): void
    {
        self::assertNull($make()->reserve('default', 60));
    }

    /** @param \Closure(): QueueStore $make */
    #[DataProvider('stores')]
    public function test_the_payload_survives_the_round_trip(\Closure $make): void
    {
        $store = $make();
        $store->push($this->job('a'));

        $reserved = $store->reserve('default', 60);

        self::assertNotNull($reserved);
        self::assertSame(\serialize(['label' => 'a']), $reserved->payload);
        self::assertSame('App\\Tests\\Fixtures\\Queue\\RecordingJob', $reserved->class);
    }

    /**
     * The property the whole design exists for. Two workers, one job, one
     * winner -- a store that hands the same job out twice charges a customer
     * twice.
     *
     * @param \Closure(): QueueStore $make
     */
    #[DataProvider('stores')]
    public function test_a_job_is_reserved_by_exactly_one_caller(\Closure $make): void
    {
        $store = $make();
        $store->push($this->job('a'));

        self::assertNotNull($store->reserve('default', 60));
        self::assertNull($store->reserve('default', 60), 'the second caller must get nothing');
    }

    /** @param \Closure(): QueueStore $make */
    #[DataProvider('stores')]
    public function test_reserving_counts_the_attempt(\Closure $make): void
    {
        $store = $make();
        $store->push($this->job('a'));

        $reserved = $store->reserve('default', 60);

        self::assertNotNull($reserved);
        self::assertSame(1, $reserved->attempts, 'attempts include the try in progress');
    }

    /** @param \Closure(): QueueStore $make */
    #[DataProvider('stores')]
    public function test_acknowledging_takes_it_off_the_queue(\Closure $make): void
    {
        $store = $make();
        $store->push($this->job('a'));

        $reserved = $store->reserve('default', 60);
        self::assertNotNull($reserved);

        $store->acknowledge($reserved);

        self::assertSame(0, $store->size('default'));
    }

    // ---- delay and order ------------------------------------------------------

    /** @param \Closure(): QueueStore $make */
    #[DataProvider('stores')]
    public function test_a_delayed_job_is_not_reserved_early(\Closure $make): void
    {
        $store = $make();
        $store->push($this->job('later', availableAt: \time() + 300));

        self::assertNull($store->reserve('default', 60));
        self::assertSame(1, $store->size('default'), 'it is still there, just not yet');
    }

    /** @param \Closure(): QueueStore $make */
    #[DataProvider('stores')]
    public function test_jobs_come_back_in_the_order_they_are_due(\Closure $make): void
    {
        $store = $make();
        $store->push($this->job('second', availableAt: \time() - 10));
        $store->push($this->job('first', availableAt: \time() - 20));

        $first = $store->reserve('default', 60);
        $second = $store->reserve('default', 60);

        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertSame('first', $first->id);
        self::assertSame('second', $second->id);
    }

    /** @param \Closure(): QueueStore $make */
    #[DataProvider('stores')]
    public function test_a_released_job_can_be_reserved_again(\Closure $make): void
    {
        $store = $make();
        $store->push($this->job('a'));

        $reserved = $store->reserve('default', 60);
        self::assertNotNull($reserved);

        $store->release($reserved->releasedAfter(0));

        $again = $store->reserve('default', 60);

        self::assertNotNull($again);
        self::assertSame('a', $again->id);
        self::assertSame(2, $again->attempts, 'the attempt count carries across the retry');
    }

    /** @param \Closure(): QueueStore $make */
    #[DataProvider('stores')]
    public function test_a_released_job_waits_out_its_delay(\Closure $make): void
    {
        $store = $make();
        $store->push($this->job('a'));

        $reserved = $store->reserve('default', 60);
        self::assertNotNull($reserved);

        $store->release($reserved->releasedAfter(300));

        self::assertNull($store->reserve('default', 60));
    }

    // ---- reservations expire ----------------------------------------------------

    /**
     * What makes a killed worker harmless, and the reason this framework needs
     * no signal handling to be correct.
     *
     * A zero-second reservation has already lapsed, which is how this is tested
     * without waiting.
     *
     * @param \Closure(): QueueStore $make
     */
    #[DataProvider('stores')]
    public function test_an_abandoned_reservation_comes_back(\Closure $make): void
    {
        $store = $make();
        $store->push($this->job('a'));

        $reserved = $store->reserve('default', 0);
        self::assertNotNull($reserved, 'reserved, and then the worker died');

        $recovered = $store->reserve('default', 60);

        self::assertNotNull($recovered, 'the reservation lapsed, so the job is available again');
        self::assertSame('a', $recovered->id);
    }

    /**
     * And it comes back having been tried, so a job that kills whatever picks
     * it up still runs out of attempts instead of cycling forever.
     *
     * @param \Closure(): QueueStore $make
     */
    #[DataProvider('stores')]
    public function test_a_recovered_job_remembers_how_often_it_has_been_tried(\Closure $make): void
    {
        $store = $make();
        $store->push($this->job('a'));

        $store->reserve('default', 0);
        $recovered = $store->reserve('default', 0);

        self::assertNotNull($recovered);
        self::assertSame(2, $recovered->attempts);
    }

    // ---- queues are separate -----------------------------------------------------

    /** @param \Closure(): QueueStore $make */
    #[DataProvider('stores')]
    public function test_a_queue_only_yields_its_own_jobs(\Closure $make): void
    {
        $store = $make();
        $store->push($this->job('a', 'default'));
        $store->push($this->job('b', 'billing'));

        $reserved = $store->reserve('billing', 60);

        self::assertNotNull($reserved);
        self::assertSame('b', $reserved->id);
        self::assertSame(1, $store->size('default'));
    }

    /** @param \Closure(): QueueStore $make */
    #[DataProvider('stores')]
    public function test_it_reports_which_queues_hold_anything(\Closure $make): void
    {
        $store = $make();
        $store->push($this->job('a', 'default'));
        $store->push($this->job('b', 'billing'));

        self::assertSame(['billing', 'default'], $store->queues());
    }

    /** @param \Closure(): QueueStore $make */
    #[DataProvider('stores')]
    public function test_clearing_one_queue_leaves_the_others(\Closure $make): void
    {
        $store = $make();
        $store->push($this->job('a', 'default'));
        $store->push($this->job('b', 'billing'));

        $store->clear('default');

        self::assertSame(0, $store->size('default'));
        self::assertSame(1, $store->size('billing'));
    }

    // ---- failures ------------------------------------------------------------------

    /** @param \Closure(): QueueStore $make */
    #[DataProvider('stores')]
    public function test_a_failed_job_leaves_the_queue_and_is_kept(\Closure $make): void
    {
        $store = $make();
        $store->push($this->job('a'));

        $reserved = $store->reserve('default', 60);
        self::assertNotNull($reserved);

        $store->fail($reserved->failedWith(new \RuntimeException('nope')));

        self::assertSame(0, $store->size('default'));
        self::assertCount(1, $store->failed());
        self::assertStringContainsString('nope', $store->failed()[0]->error ?? '');
    }

    /** @param \Closure(): QueueStore $make */
    #[DataProvider('stores')]
    public function test_clearing_a_queue_does_not_discard_failures(\Closure $make): void
    {
        $store = $make();
        $store->push($this->job('a'));
        $reserved = $store->reserve('default', 60);
        self::assertNotNull($reserved);
        $store->fail($reserved->failedWith(new \RuntimeException('nope')));

        $store->clear();

        self::assertCount(1, $store->failed(), 'a failed job nobody can find is a failed job nobody can retry');
    }

    /** @param \Closure(): QueueStore $make */
    #[DataProvider('stores')]
    public function test_a_failure_can_be_discarded(\Closure $make): void
    {
        $store = $make();
        $store->push($this->job('a'));
        $reserved = $store->reserve('default', 60);
        self::assertNotNull($reserved);
        $store->fail($reserved->failedWith(new \RuntimeException('nope')));

        $store->forget('a');

        self::assertSame([], $store->failed());
    }

    /** @param \Closure(): QueueStore $make */
    #[DataProvider('stores')]
    public function test_the_trace_it_was_queued_from_survives_every_step(\Closure $make): void
    {
        $traceparent = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';
        $store = $make();
        $job = $this->job('a');
        $store->push(new QueuedJob($job->id, $job->queue, $job->class, $job->payload, availableAt: $job->availableAt, createdAt: $job->createdAt, traceParent: $traceparent));

        $reserved = $store->reserve('default', 60);
        self::assertNotNull($reserved);
        self::assertSame($traceparent, $reserved->traceParent);

        $store->release($reserved->releasedAfter(0));
        $again = $store->reserve('default', 60);
        self::assertNotNull($again);
        self::assertSame($traceparent, $again->traceParent);

        $store->fail($again->failedWith(new \RuntimeException('nope')));
        self::assertSame($traceparent, $store->failed()[0]->traceParent ?? null);
    }

    /** @param \Closure(): QueueStore $make */
    #[DataProvider('stores')]
    public function test_every_store_can_say_what_it_is(\Closure $make): void
    {
        self::assertNotSame('', $make()->describe());
    }
}
