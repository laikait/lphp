<?php

declare(strict_types=1);

namespace App\Tests\Feature;

use App\Engine\Cli\CommandDispatcher;
use App\Engine\Cli\CommandRegistry;
use App\Engine\Cli\ConsoleKernel;
use App\Engine\Cli\Output;
use App\Engine\Core\Application;
use App\Engine\Core\ExecutionContext;
use App\Engine\Core\HttpKernel;
use App\Engine\Error\ErrorHandler;
use App\Engine\Hook\HookEngine;
use App\Engine\Http\Request;
use App\Engine\Http\Response;
use App\Engine\Metrics\Metrics;
use App\Engine\Queue\Queue;
use App\Engine\Queue\Worker;
use App\Engine\Queue\WorkerOptions;
use App\Tests\Fixtures\Queue\TracedJob;
use App\Tests\Support\TestCase;

/** Prometheus metrics, through the application as shipped: recorded by route pattern, served behind a token. */
final class MetricsSliceTest extends TestCase
{
    private const TOKEN = 'scrape-token-for-tests-0001';

    /** @param array<string, mixed> $config */
    private function app(array $config = []): Application
    {
        return $this->shippedApplication(\array_replace_recursive([
            // Not debug: a debug error page shows source, which names every metric.
            'app' => ['debug' => false],
            'metrics' => ['enabled' => true, 'store' => 'memory', 'token' => self::TOKEN],
            'storage' => ['disks' => ['local' => ['driver' => 'memory']]],
        ], $config))->boot();
    }

    private function get(Application $app, string $path, ?string $token = self::TOKEN): Response
    {
        $kernel = $app->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $kernel);

        return $kernel->handle(Request::create('GET', $path, $token === null ? [] : ['headers' => ['Authorization' => 'Bearer ' . $token]]));
    }

    // ---- what is recorded --------------------------------------------------------

    public function test_requests_are_counted_by_route_pattern_never_by_path(): void
    {
        $app = $this->app();
        $this->get($app, '/files/one');
        $this->get($app, '/files/two');
        $this->get($app, '/no/such/page');

        $text = $app->container()->get(Metrics::class)->render();

        self::assertStringContainsString('lphp_http_requests_total{method="GET",route="/files/{disk}",status="403"} 2', $text);
        self::assertStringContainsString('lphp_http_requests_total{method="GET",route="(none)",status="404"} 1', $text);
        self::assertStringNotContainsString('/files/one', $text);
        self::assertStringNotContainsString('/no/such/page', $text);
        self::assertStringContainsString('lphp_http_request_duration_seconds_count{method="GET",route="/files/{disk}"} 2', $text);
    }

    public function test_an_unknown_method_is_counted_as_other(): void
    {
        $app = $this->app();
        $kernel = $app->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $kernel);
        $kernel->handle(Request::create('BREW', '/health'));

        self::assertStringContainsString('method="OTHER"', $app->container()->get(Metrics::class)->render());
    }

    public function test_jobs_are_counted_by_outcome(): void
    {
        TracedJob::reset();
        $app = $this->app(['queue' => ['store' => 'memory']]);
        $container = $app->container();
        $queue = $container->get(Queue::class);
        $worker = $container->get(Worker::class);

        $queue->push(new TracedJob());
        $worker->runOnce(new WorkerOptions(tries: 1, timeout: 60, sleep: 0, stopWhenEmpty: true));
        $queue->push(new TracedJob(fail: true));
        $worker->runOnce(new WorkerOptions(tries: 2, timeout: 60, sleep: 0, stopWhenEmpty: true));
        $queue->push(new TracedJob(fail: true), 'mail');
        $worker->runOnce(new WorkerOptions(queue: 'mail', tries: 1, timeout: 60, sleep: 0, stopWhenEmpty: true));

        $text = $container->get(Metrics::class)->render();

        self::assertStringContainsString('lphp_jobs_total{queue="default",outcome="succeeded"} 1', $text);
        self::assertStringContainsString('lphp_jobs_total{queue="default",outcome="retried"} 1', $text);
        self::assertStringContainsString('lphp_jobs_total{queue="mail",outcome="failed"} 1', $text);
        self::assertStringContainsString('lphp_job_duration_seconds_count{queue="default"} 2', $text);
        self::assertStringContainsString('lphp_queue_jobs{queue="default"} 1', $text, 'the retried job is waiting again');
    }

    public function test_the_queue_gauge_is_left_out_when_nothing_ever_waits(): void
    {
        self::assertStringNotContainsString('lphp_queue_jobs', $this->app(['queue' => ['store' => 'sync']])->container()->get(Metrics::class)->render());
    }

    public function test_the_running_versions_are_reported(): void
    {
        self::assertStringContainsString(
            \sprintf('lphp_info{version="%s",php="%s"} 1', Application::VERSION, \PHP_VERSION),
            $this->app()->container()->get(Metrics::class)->render(),
        );
    }

    public function test_switched_off_nothing_is_attached(): void
    {
        $app = $this->app(['metrics' => ['enabled' => false]]);
        $this->get($app, '/health');

        self::assertSame('', $app->container()->get(Metrics::class)->render());
        self::assertSame([], $app->container()->get(Metrics::class)->store()->all());
    }

    // ---- GET /metrics --------------------------------------------------------------

    public function test_prometheus_is_served_with_the_right_token(): void
    {
        $app = $this->app();
        $this->get($app, '/health');

        $response = $this->get($app, '/metrics');

        self::assertSame(200, $response->status());
        self::assertSame(Metrics::CONTENT_TYPE, $response->header('Content-Type'));
        self::assertSame('no-store', $response->header('Cache-Control'));
        self::assertStringContainsString('# TYPE lphp_http_requests_total counter', $response->body());
        self::assertStringContainsString('route="/health",status="200"', $response->body());
    }

    public function test_without_the_right_token_nothing_is_served(): void
    {
        $app = $this->app();

        self::assertSame(401, $this->get($app, '/metrics', null)->status());
        self::assertSame(401, $this->get($app, '/metrics', 'wrong-token')->status());
        self::assertStringNotContainsString('lphp_', $this->get($app, '/metrics', 'wrong-token')->body());
    }

    public function test_without_a_configured_token_the_page_is_refused(): void
    {
        $response = $this->get($this->app(['metrics' => ['token' => null]]), '/metrics', '');

        self::assertSame(403, $response->status());
        self::assertStringNotContainsString('lphp_', $response->body());
    }

    public function test_switched_off_the_page_does_not_exist(): void
    {
        self::assertSame(404, $this->get($this->app(['metrics' => ['enabled' => false]]), '/metrics')->status());
    }

    // ---- php laika metrics --------------------------------------------------------

    public function test_the_command_prints_the_page_and_can_clear_it(): void
    {
        $app = $this->app();
        $this->get($app, '/health');

        [$status, $output] = $this->console($app, 'metrics');
        self::assertSame(0, $status);
        self::assertStringContainsString('route="/health"', $output);

        [$status] = $this->console($app, 'metrics', '--clear');
        self::assertSame(0, $status);
        self::assertSame([], $app->container()->get(Metrics::class)->store()->all());
    }

    public function test_the_command_says_when_metrics_are_off(): void
    {
        [$status, $output] = $this->console($this->app(['metrics' => ['enabled' => false]]), 'metrics');

        self::assertSame(1, $status);
        self::assertStringContainsString('METRICS_ENABLED', $output);
    }

    /** @return array{int, string} */
    private function console(Application $app, string ...$arguments): array
    {
        $stream = \fopen('php://memory', 'r+');
        self::assertIsResource($stream);

        $status = (new ConsoleKernel(
            $app->container()->get(CommandRegistry::class),
            $app->container()->get(CommandDispatcher::class),
            $app->container()->get(HookEngine::class),
            $app->container()->get(ErrorHandler::class),
            new Output($stream),
        ))->handle(ExecutionContext::cli(\array_values(['laika', ...$arguments])));

        \rewind($stream);
        $output = (string) \stream_get_contents($stream);
        \fclose($stream);

        return [$status, $output];
    }
}
