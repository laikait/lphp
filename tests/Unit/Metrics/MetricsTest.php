<?php

declare(strict_types=1);

namespace App\Tests\Unit\Metrics;

use App\Engine\Metrics\Metrics;
use App\Engine\Metrics\MetricsStore;
use App\Engine\Metrics\Stores\MemoryStore;
use App\Tests\Support\TestCase;

/** Declaring, recording, and the Prometheus text format 0.0.4. */
final class MetricsTest extends TestCase
{
    public function test_a_counter_renders_with_its_help_and_type(): void
    {
        $metrics = new Metrics(new MemoryStore());
        $metrics->counter('shop_orders_total', 'Orders placed.', ['channel']);
        $metrics->increment('shop_orders_total', ['channel' => 'web']);
        $metrics->increment('shop_orders_total', ['channel' => 'web']);
        $metrics->increment('shop_orders_total', ['channel' => 'api'], 3);

        self::assertSame(<<<'TEXT'
            # HELP shop_orders_total Orders placed.
            # TYPE shop_orders_total counter
            shop_orders_total{channel="api"} 3
            shop_orders_total{channel="web"} 2

            TEXT, $metrics->render());
    }

    public function test_a_declared_metric_with_nothing_recorded_still_says_what_it_is(): void
    {
        $metrics = new Metrics(new MemoryStore());
        $metrics->counter('shop_orders_total', 'Orders placed.');

        self::assertSame("# HELP shop_orders_total Orders placed.\n# TYPE shop_orders_total counter\n", $metrics->render());
    }

    public function test_a_histogram_is_cumulative_and_its_buckets_are_in_order(): void
    {
        $metrics = new Metrics(new MemoryStore());
        $metrics->histogram('job_seconds', 'Job time.', ['queue'], [10, 0.5, 2.5]);
        $metrics->observe('job_seconds', ['queue' => 'mail'], 0.2);
        $metrics->observe('job_seconds', ['queue' => 'mail'], 3);
        $metrics->observe('job_seconds', ['queue' => 'mail'], 30);

        self::assertSame(<<<'TEXT'
            # HELP job_seconds Job time.
            # TYPE job_seconds histogram
            job_seconds_bucket{queue="mail",le="0.5"} 1
            job_seconds_bucket{queue="mail",le="2.5"} 1
            job_seconds_bucket{queue="mail",le="10"} 2
            job_seconds_bucket{queue="mail",le="+Inf"} 3
            job_seconds_sum{queue="mail"} 33.2
            job_seconds_count{queue="mail"} 3

            TEXT, $metrics->render());
    }

    public function test_a_gauge_is_read_when_rendered(): void
    {
        $depth = 4;
        $metrics = new Metrics(new MemoryStore());
        $metrics->gauge('queue_jobs', 'Jobs waiting.', ['queue'], static function () use (&$depth): array {
            return [[['queue' => 'default'], $depth]];
        });

        self::assertStringContainsString('queue_jobs{queue="default"} 4', $metrics->render());
        $depth = 7;
        self::assertStringContainsString('queue_jobs{queue="default"} 7', $metrics->render());
    }

    public function test_label_values_and_help_are_escaped(): void
    {
        $metrics = new Metrics(new MemoryStore());
        $metrics->counter('odd_total', "Help with a \\ and a\nnewline.", ['value']);
        $metrics->increment('odd_total', ['value' => "a \"quote\", a \\ and a\nnewline"]);

        $text = $metrics->render();

        self::assertStringContainsString('# HELP odd_total Help with a \\\\ and a\\nnewline.', $text);
        self::assertStringContainsString('odd_total{value="a \\"quote\\", a \\\\ and a\\nnewline"} 1', $text);
        self::assertCount(4, \explode("\n", $text), 'nothing a label carries can start a line of its own');
    }

    public function test_labels_are_written_in_the_declared_order(): void
    {
        $metrics = new Metrics(new MemoryStore());
        $metrics->counter('http_total', 'Requests.', ['method', 'status']);
        $metrics->increment('http_total', ['status' => 200, 'method' => 'GET']);

        self::assertStringContainsString('http_total{method="GET",status="200"} 1', $metrics->render());
    }

    public function test_recording_a_metric_never_declared_throws(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('No counter named shop_ordres_total');

        (new Metrics(new MemoryStore()))->increment('shop_ordres_total');
    }

    public function test_recording_with_other_labels_throws(): void
    {
        $metrics = new Metrics(new MemoryStore());
        $metrics->counter('shop_orders_total', 'Orders placed.', ['channel']);

        $this->expectException(\InvalidArgumentException::class);
        $metrics->increment('shop_orders_total', ['user' => '42']);
    }

    public function test_observing_a_counter_throws(): void
    {
        $metrics = new Metrics(new MemoryStore());
        $metrics->counter('shop_orders_total', 'Orders placed.');

        $this->expectException(\InvalidArgumentException::class);
        $metrics->observe('shop_orders_total', [], 1);
    }

    public function test_a_counter_cannot_go_down(): void
    {
        $metrics = new Metrics(new MemoryStore());
        $metrics->counter('shop_orders_total', 'Orders placed.');

        $this->expectException(\InvalidArgumentException::class);
        $metrics->increment('shop_orders_total', [], -1);
    }

    /** @return array<string, array{\Closure(Metrics): Metrics}> */
    public static function invalidDeclarations(): array
    {
        return [
            'a name with a dash' => [static fn(Metrics $m) => $m->counter('shop-orders', 'x')],
            'a name starting with a digit' => [static fn(Metrics $m) => $m->counter('1orders', 'x')],
            'a reserved label' => [static fn(Metrics $m) => $m->counter('orders_total', 'x', ['__name'])],
            'a label with a dot' => [static fn(Metrics $m) => $m->counter('orders_total', 'x', ['user.id'])],
            'le on a histogram' => [static fn(Metrics $m) => $m->histogram('seconds', 'x', ['le'])],
            'no buckets' => [static fn(Metrics $m) => $m->histogram('seconds', 'x', [], [])],
        ];
    }

    /** @param \Closure(Metrics): Metrics $declare */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidDeclarations')]
    public function test_an_invalid_declaration_is_refused(\Closure $declare): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $declare(new Metrics(new MemoryStore()));
    }

    public function test_declaring_the_same_metric_twice_is_fine_and_differently_is_not(): void
    {
        $metrics = new Metrics(new MemoryStore());
        $metrics->counter('orders_total', 'Orders.', ['channel']);
        $metrics->counter('orders_total', 'Orders.', ['channel']);

        $this->expectException(\InvalidArgumentException::class);
        $metrics->counter('orders_total', 'Orders.', ['plan']);
    }

    public function test_switched_off_recording_does_nothing_and_does_not_check(): void
    {
        $store = new MemoryStore();
        $metrics = new Metrics($store, enabled: false);

        $metrics->increment('never_declared_total');
        $metrics->observe('never_declared_seconds', [], 1);

        self::assertSame([], $store->all());
        self::assertFalse($metrics->isEnabled());
    }

    public function test_a_batch_is_one_write(): void
    {
        $store = new class implements MetricsStore {
            /** @var list<array<string, float>> */
            public array $writes = [];

            public function describe(): string
            {
                return 'spy';
            }

            public function add(array $deltas): void
            {
                $this->writes[] = $deltas;
            }

            public function all(): array
            {
                return [];
            }

            public function clear(): void {}
        };

        $metrics = new Metrics($store);
        $metrics->counter('a_total', 'A.')->histogram('b_seconds', 'B.', [], [1]);
        $metrics->batch(static function (Metrics $metrics): void {
            $metrics->increment('a_total');
            $metrics->increment('a_total');
            $metrics->observe('b_seconds', [], 0.5);
        });

        self::assertCount(1, $store->writes);
        self::assertCount(4, $store->writes[0], 'one counter series, and the histogram\'s count, sum and one bucket');
        self::assertContains(2.0, $store->writes[0], 'two increments of one series, added together');
    }

    public function test_a_failed_batch_writes_nothing(): void
    {
        $store = new MemoryStore();
        $metrics = new Metrics($store);
        $metrics->counter('a_total', 'A.');

        try {
            $metrics->batch(static function (Metrics $metrics): void {
                $metrics->increment('a_total');

                throw new \RuntimeException('half way');
            });
        } catch (\RuntimeException) {
        }

        self::assertSame([], $store->all());
    }
}
