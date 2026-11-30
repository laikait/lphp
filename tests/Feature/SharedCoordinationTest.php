<?php

declare(strict_types=1);

namespace App\Tests\Feature;

use App\Engine\Cache\RedisConnection;
use App\Engine\Config\ConfigurationException;
use App\Engine\Database\ConnectionManager;
use App\Engine\Migration\Migrator;
use App\Engine\Scheduler\Locks\DatabaseLock;
use App\Engine\Scheduler\Locks\RedisLock;
use App\Engine\Scheduler\ScheduleCollector;
use App\Engine\Scheduler\ScheduleOutcome;
use App\Engine\Scheduler\Scheduler;
use App\Engine\Security\Counters\DatabaseStore;
use App\Engine\Security\Counters\RedisStore;
use App\Engine\Security\RateLimiter;
use App\Tests\Support\TestCase;

final class SharedCoordinationTest extends TestCase
{
    public function test_an_unknown_counter_store_rejects_the_configuration(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('security.counters');

        $this->shippedApplication(['security' => ['counters' => 'databse']])->boot();
    }

    public function test_independent_connections_and_two_runners_share_counts_and_minutes(): void
    {
        $file = \tempnam(\sys_get_temp_dir(), 'lphp-coordination-');
        self::assertIsString($file);

        try {
            $config = [
                'database' => ['connections' => ['default' => ['dsn' => 'sqlite::memory:'], 'coordination' => ['dsn' => 'sqlite:' . $file]]],
                'security' => ['counters' => 'database', 'counters_connection' => 'coordination'],
                'scheduler' => ['lock' => 'database', 'lock_connection' => 'coordination'],
            ];
            $app = $this->shippedApplication($config)->boot();
            $migrations = $app->container()->get(Migrator::class);
            self::assertSame(0, $migrations->migrate());
            self::assertSame(2, $migrations->migrate('coordination'));
            $second = $this->shippedApplication($config)->boot();
            $left = $app->container()->get(RateLimiter::class)->store();
            $right = $second->container()->get(RateLimiter::class)->store();
            self::assertInstanceOf(DatabaseStore::class, $left);
            self::assertSame(1, ($first = $left->hit('checkout', 60))->count);
            self::assertSame(2, ($count = $right->hit('checkout', 120))->count);
            self::assertSame($first->expiresAt, $count->expiresAt);
            self::assertSame(2, $left->peek('checkout')?->count);
            $connection = $app->container()->get(ConnectionManager::class)->connection('coordination');
            $connection->table(DatabaseStore::TABLE)->where('id', \hash('sha256', 'checkout'))->update(['expires_at' => \time() - 1]);
            self::assertSame(1, $right->hit('checkout', 60)->count);
            self::assertTrue($left->clear('checkout'));
            self::assertNull($right->peek('checkout'));

            $runs = 0;
            $one = $app->container()->get(Scheduler::class);
            $two = $second->container()->get(Scheduler::class);
            foreach ([$one, $two] as $runner) {
                (new ScheduleCollector($runner->schedules(), $app->container()->get(\App\Engine\Cli\CommandRegistry::class)))
                    ->call('billing', static function () use (&$runs): void {
                        ++$runs;
                    })->everyMinute();
            }
            $now = new \DateTimeImmutable();
            self::assertSame(ScheduleOutcome::Ran, $one->run($now)[0]->outcome);
            self::assertSame(ScheduleOutcome::Skipped, $two->run($now)[0]->outcome);
            self::assertSame(1, $runs);
            self::assertSame(ScheduleOutcome::Ran, $two->runOne($two->schedules()->all()[0])->outcome);
            self::assertSame(2, $runs);
            $lock = $one->lock();
            self::assertInstanceOf(DatabaseLock::class, $lock);
            self::assertTrue($lock->acquire('slow', 60, 'owner-a'));
            self::assertFalse($two->lock()->acquire('slow', 60));
            self::assertFalse($lock->release('slow', 'owner-b'));
            self::assertTrue($lock->release('slow', 'owner-a'));
        } finally {
            if (isset($app)) {
                $app->container()->get(ConnectionManager::class)->disconnectAll();
            }
            if (isset($second)) {
                $second->container()->get(ConnectionManager::class)->disconnectAll();
            }
            unset($lock, $runner, $one, $two, $connection, $left, $right, $migrations, $app, $second);
            \gc_collect_cycles();
            \unlink($file);
        }
    }

    public function test_redis_shared_windows_and_owner_checked_releases(): void
    {
        $url = \getenv('LPHP_TEST_REDIS_URL');
        if ($url === false || $url === '') {
            self::markTestSkipped('Set LPHP_TEST_REDIS_URL to run the Redis integration test.');
        }
        $prefix = 'lphp-test-' . \bin2hex(\random_bytes(12));
        $a = new RedisConnection($url, $prefix);
        $b = new RedisConnection($url, $prefix);
        $left = new RedisStore($a);
        $right = new RedisStore($b);
        $first = $left->hit('checkout', 60);
        $second = $right->hit('checkout', 120);
        self::assertSame(2, $second->count);
        self::assertSame($first->expiresAt, $second->expiresAt);
        $one = new RedisLock($a);
        $two = new RedisLock($b);
        self::assertTrue($one->acquire('slow', 15, 'first'));
        self::assertFalse($two->acquire('slow', 15, 'second'));
        self::assertFalse($two->release('slow', 'second'));
        self::assertSame(['slow'], $two->held());
        self::assertTrue($one->release('slow', 'first'));
        self::assertTrue($one->claimOccurrence('slow', $minute = \intdiv(\time(), 60)));
        self::assertFalse($two->claimOccurrence('slow', $minute));
        self::assertTrue($left->flush());
        self::assertNull($right->peek('checkout'));
        foreach ($a->keys($a->key('occurrence:')) as $key) {
            $a->command(['DEL', $key]);
        }
    }
}
