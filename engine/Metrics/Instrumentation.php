<?php

declare(strict_types=1);

namespace App\Engine\Metrics;

use App\Engine\Http\Request;
use App\Engine\Http\Response;
use App\Engine\Observability\Tracer;
use App\Engine\Queue\Queue;
use App\Engine\Queue\QueuedJob;
use App\Engine\Queue\Stores\SyncStore;
use App\Engine\Routing\MatchStatus;
use App\Engine\Routing\RouteMatch;

/**
 * The metrics the framework records about itself, and the listeners that
 * record them. Attached by the bootstrap only when metrics are on.
 *
 *     lphp_http_requests_total{method, route, status}        counter
 *     lphp_http_request_duration_seconds{method, route}      histogram
 *     lphp_jobs_total{queue, outcome}                        counter: succeeded, failed, retried
 *     lphp_job_duration_seconds{queue}                       histogram
 *     lphp_queue_jobs{queue}                                 gauge, read at scrape time
 *     lphp_info{version, php}                                gauge, always 1
 *
 * **route is the route's pattern** -- /customers/{id}, not /customers/42 -- and
 * "(none)" for anything no route answered: a 404, an asset, MCP. A path would
 * be a new series for every id, and a client could make up as many as it
 * liked. method is one of the standard methods or OTHER, for the same reason.
 *
 * **Recording never fails a request.** A store that cannot be written loses
 * the sample; the response goes out regardless. The scrape is where a broken
 * store shows, as an error.
 */
final class Instrumentation
{
    private const METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];

    private const NO_ROUTE = '(none)';

    /** The route the current request matched; reset as each request begins. */
    private ?string $route = null;

    /** @var array<string, int> job id => hrtime when it started */
    private array $jobsStarted = [];

    private int $failures = 0;

    public function __construct(
        private readonly Metrics $metrics,
        private readonly Tracer $tracer,
        private readonly string $version,
    ) {}

    /**
     * Declare the framework's own metrics.
     *
     * @param list<float>|null $buckets histogram bounds in seconds; null is Prometheus's defaults
     */
    public function declare(?Queue $queue = null, ?array $buckets = null): void
    {
        $this->metrics
            ->counter('lphp_http_requests_total', 'HTTP requests answered, by route pattern and status.', ['method', 'route', 'status'])
            ->histogram('lphp_http_request_duration_seconds', 'Time to answer an HTTP request, until the response was ready to send.', ['method', 'route'], $buckets)
            ->counter('lphp_jobs_total', 'Queued jobs run, by outcome: succeeded, failed (gave up) or retried.', ['queue', 'outcome'])
            ->histogram('lphp_job_duration_seconds', 'Time a queued job ran, whatever its outcome.', ['queue'], $buckets)
            ->gauge('lphp_info', 'The running framework and PHP versions.', ['version', 'php'], fn(): array => [
                [['version' => $this->version, 'php' => \PHP_VERSION], 1],
            ]);

        if ($queue !== null && !$queue->store() instanceof SyncStore) {
            $this->metrics->gauge('lphp_queue_jobs', 'Jobs waiting or running on each queue, failed jobs not included.', ['queue'], static function () use ($queue): array {
                $series = [];

                foreach ($queue->queues() as $name) {
                    $series[] = [['queue' => $name], $queue->pending($name)];
                }

                return $series;
            });
        }
    }

    /** request.received: a new request, so no route yet. */
    public function onRequest(): void
    {
        $this->route = null;
    }

    /** route.match, last: the route that will answer, whatever earlier listeners decided. */
    public function onRouteMatch(RouteMatch $match): RouteMatch
    {
        $this->route = $match->status === MatchStatus::Matched && $match->route !== null ? $match->route->path() : null;

        return $match;
    }

    /** response.instance, after everything else has had its say about the response. */
    public function onResponse(Response $response, ?Request $request = null): Response
    {
        $method = \strtoupper($request?->method() ?? 'GET');
        $method = \in_array($method, self::METHODS, true) ? $method : 'OTHER';
        $route = $this->route ?? self::NO_ROUTE;
        $seconds = $this->tracer->current()->elapsedNanoseconds() / 1e9;
        $this->route = null;

        $this->safely(function () use ($method, $route, $response, $seconds): void {
            $this->metrics->batch(static function (Metrics $metrics) use ($method, $route, $response, $seconds): void {
                $metrics->increment('lphp_http_requests_total', ['method' => $method, 'route' => $route, 'status' => $response->status()]);
                $metrics->observe('lphp_http_request_duration_seconds', ['method' => $method, 'route' => $route], $seconds);
            });
        });

        return $response;
    }

    /** job.started */
    public function onJobStarted(QueuedJob $queued): void
    {
        $this->jobsStarted[$queued->id] = \hrtime(true);
    }

    /** job.finished */
    public function onJobFinished(QueuedJob $queued): void
    {
        $this->recordJob($queued, 'succeeded');
    }

    /** job.failed, from a worker: retried while it has attempts left, failed once it has none. */
    public function onJobFailed(\Throwable $error, QueuedJob $queued, bool $willRetry): void
    {
        $this->recordJob($queued, $willRetry ? 'retried' : 'failed');
    }

    /** How many samples were lost to a store that could not be written, in this process. */
    public function failures(): int
    {
        return $this->failures;
    }

    private function recordJob(QueuedJob $queued, string $outcome): void
    {
        $started = $this->jobsStarted[$queued->id] ?? null;
        unset($this->jobsStarted[$queued->id]);

        $this->safely(function () use ($queued, $outcome, $started): void {
            $this->metrics->batch(static function (Metrics $metrics) use ($queued, $outcome, $started): void {
                $metrics->increment('lphp_jobs_total', ['queue' => $queued->queue, 'outcome' => $outcome]);

                // A job that failed before it started -- a payload that no longer
                // unserialises -- has no duration to report.
                if ($started !== null) {
                    $metrics->observe('lphp_job_duration_seconds', ['queue' => $queued->queue], (\hrtime(true) - $started) / 1e9);
                }
            });
        });
    }

    /** @param \Closure(): void $record */
    private function safely(\Closure $record): void
    {
        try {
            $record();
        } catch (\Throwable) {
            ++$this->failures;
        }
    }
}
