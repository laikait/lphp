<?php

declare(strict_types=1);

namespace App\Engine\Cli\Commands;

use App\Engine\Cli\Output;
use App\Engine\Metrics\Metrics;

/**
 * What GET /metrics would answer, without a token or a web server.
 *
 * For checking that metrics are recorded at all, and for a node_exporter
 * textfile collector on a machine that should not serve the page. --clear
 * starts every counter again from zero, which Prometheus reads as a restart.
 */
final class MetricsCommand
{
    public function __construct(private readonly Metrics $metrics) {}

    public function __invoke(Output $output, bool $clear = false): int
    {
        if (!$this->metrics->isEnabled()) {
            $output->line('Metrics are off. Set METRICS_ENABLED=true to record them.');

            return 1;
        }

        if ($clear) {
            $this->metrics->store()->clear();
            $output->line('Cleared: ' . $this->metrics->store()->describe());

            return 0;
        }

        $output->write($this->metrics->render());

        return 0;
    }
}
