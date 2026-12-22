<?php

declare(strict_types=1);

namespace App\Tests\Unit\Metrics;

use App\Engine\Cache\RedisConnection;
use App\Engine\Metrics\MetricsStore;
use App\Engine\Metrics\Stores\FileStore;
use App\Engine\Metrics\Stores\MemoryStore;
use App\Engine\Metrics\Stores\RedisStore;
use App\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** What every metrics store must do: add, never overwrite; list; forget. */
final class StoreConformanceTest extends TestCase
{
    /** @var list<string> */
    private static array $directories = [];

    protected function setUp(): void
    {
        if ($this->dataName() === 'redis' && !\getenv('LPHP_TEST_REDIS_URL')) {
            self::markTestSkipped('Set LPHP_TEST_REDIS_URL to run Redis conformance tests.');
        }
    }

    public static function tearDownAfterClass(): void
    {
        foreach (self::$directories as $directory) {
            @\unlink($directory . '/metrics.json');
            @\rmdir($directory);
        }

        self::$directories = [];
    }

    /** @return array<string, array{\Closure(): MetricsStore}> */
    public static function stores(): array
    {
        return [
            'memory' => [static fn(): MetricsStore => new MemoryStore()],
            'file' => [static function (): MetricsStore {
                $directory = \sys_get_temp_dir() . '/metrics-' . \bin2hex(\random_bytes(6));
                self::$directories[] = $directory;

                return new FileStore($directory);
            }],
            'redis' => [static fn(): MetricsStore => new RedisStore(
                new RedisConnection(\getenv('LPHP_TEST_REDIS_URL') ?: 'redis://127.0.0.1:6379', 'lphp-contract-' . \bin2hex(\random_bytes(12))),
            )],
        ];
    }

    /** @param \Closure(): MetricsStore $make */
    #[DataProvider('stores')]
    public function test_a_new_store_holds_nothing(\Closure $make): void
    {
        self::assertSame([], $make()->all());
    }

    /** @param \Closure(): MetricsStore $make */
    #[DataProvider('stores')]
    public function test_additions_accumulate(\Closure $make): void
    {
        $store = $make();
        $store->add(['a' => 1.0, 'b' => 2.5]);
        $store->add(['a' => 1.0]);

        self::assertEqualsWithDelta(['a' => 2.0, 'b' => 2.5], self::sorted($store->all()), 1e-9);
    }

    /** @param \Closure(): MetricsStore $make */
    #[DataProvider('stores')]
    public function test_fractions_survive(\Closure $make): void
    {
        $store = $make();
        $store->add(['sum' => 0.1]);
        $store->add(['sum' => 0.2]);
        $store->add(['tiny' => 0.00001]);

        $all = $store->all();
        self::assertEqualsWithDelta(0.3, $all['sum'] ?? null, 1e-9);
        self::assertEqualsWithDelta(0.00001, $all['tiny'] ?? null, 1e-12);
    }

    /** Keys are JSON from Metrics: quotes, braces and non-ASCII must come back byte for byte. */
    #[DataProvider('stores')]
    public function test_keys_come_back_exactly(\Closure $make): void
    {
        $key = '["lphp_http_requests_total",{"route":"/caf\u00e9/{id}","quote":"say \"hi\""}]';
        $store = $make();
        $store->add([$key => 1.0]);

        self::assertSame([$key], \array_keys($store->all()));
    }

    /** @param \Closure(): MetricsStore $make */
    #[DataProvider('stores')]
    public function test_an_empty_batch_is_harmless(\Closure $make): void
    {
        $store = $make();
        $store->add([]);

        self::assertSame([], $store->all());
    }

    /** @param \Closure(): MetricsStore $make */
    #[DataProvider('stores')]
    public function test_clearing_forgets_everything(\Closure $make): void
    {
        $store = $make();
        $store->add(['a' => 3.0]);
        $store->clear();

        self::assertSame([], $store->all());
        $store->add(['a' => 1.0]);
        self::assertEqualsWithDelta(['a' => 1.0], $store->all(), 1e-9, 'counting starts again from zero');
    }

    /** @param \Closure(): MetricsStore $make */
    #[DataProvider('stores')]
    public function test_every_store_can_say_what_it_is(\Closure $make): void
    {
        self::assertNotSame('', $make()->describe());
    }

    public function test_the_file_store_is_shared_by_every_process_on_the_machine(): void
    {
        $directory = \sys_get_temp_dir() . '/metrics-' . \bin2hex(\random_bytes(6));
        self::$directories[] = $directory;

        (new FileStore($directory))->add(['a' => 1.0]);
        (new FileStore($directory))->add(['a' => 1.0]);

        self::assertEqualsWithDelta(['a' => 2.0], (new FileStore($directory))->all(), 1e-9);
    }

    public function test_the_file_store_starts_again_from_a_file_that_is_not_its_own(): void
    {
        $directory = \sys_get_temp_dir() . '/metrics-' . \bin2hex(\random_bytes(6));
        self::$directories[] = $directory;
        \mkdir($directory);
        \file_put_contents($directory . '/metrics.json', '{"a": 1, "trunc');

        $store = new FileStore($directory);
        $store->add(['a' => 1.0]);

        self::assertEqualsWithDelta(['a' => 1.0], $store->all(), 1e-9);
    }

    /**
     * @param array<string, float> $values
     *
     * @return array<string, float>
     */
    private static function sorted(array $values): array
    {
        \ksort($values);

        return $values;
    }
}
