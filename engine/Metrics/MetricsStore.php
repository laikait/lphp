<?php

declare(strict_types=1);

namespace App\Engine\Metrics;

/**
 * Where metric values accumulate between a request that records them and the
 * scrape that reads them.
 *
 * A PHP process ends with its request, so a counter held in memory has been
 * forgotten before Prometheus asks for it. Every value therefore lives in a
 * store, and every write is an addition: two processes adding to the same
 * series at once must both be counted.
 *
 * Keys are opaque to a store. Metrics builds them, and a store only adds to
 * them, lists them and forgets them.
 */
interface MetricsStore
{
    /** One line for `metrics` and about, e.g. "file system/Metrics". */
    public function describe(): string;

    /**
     * Add every delta to its key, all at once: no reader sees half of them.
     *
     * @param array<string, float> $deltas key => amount to add
     */
    public function add(array $deltas): void;

    /** @return array<string, float> every key and its total */
    public function all(): array;

    /** Forget everything. */
    public function clear(): void;
}
