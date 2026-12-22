<?php

declare(strict_types=1);

namespace App\Engine\Metrics;

use App\Engine\Config\Config;
use App\Engine\Http\HttpException;
use App\Engine\Http\Request;
use App\Engine\Http\Response;

/**
 * GET /metrics, for Prometheus.
 *
 * **A token is required, always.** The page names every route, how often each
 * is used and how often it fails, and what is waiting on each queue: a map of
 * the application for anybody who can read it. Prometheus sends the token as
 *
 *     authorization:
 *       credentials: <METRICS_TOKEN>
 *
 * in its scrape configuration. Without a token configured the page answers
 * 403, rather than quietly serving to everyone.
 *
 * Off (metrics.enabled false) answers 404, as if there were no such page.
 */
final class MetricsEndpoint
{
    public function __construct(
        private readonly Metrics $metrics,
        private readonly Config $config,
    ) {}

    public function __invoke(Request $request): Response
    {
        if (!$this->metrics->isEnabled()) {
            throw HttpException::notFound($request->path());
        }

        $token = $this->config->string('metrics.token') ?? '';

        if ($token === '') {
            throw HttpException::forbidden('Set METRICS_TOKEN to serve metrics.');
        }

        $given = $request->header('Authorization') ?? '';

        if (\preg_match('/^Bearer\s+(\S+)$/i', \trim($given), $match) !== 1 || !\hash_equals($token, $match[1])) {
            throw HttpException::unauthorized('A metrics token is required.');
        }

        return new Response($this->metrics->render(), 200, [
            'Content-Type' => Metrics::CONTENT_TYPE,
            'Cache-Control' => 'no-store',
        ]);
    }
}
