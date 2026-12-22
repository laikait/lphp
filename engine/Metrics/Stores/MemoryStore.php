<?php

declare(strict_types=1);

namespace App\Engine\Metrics\Stores;

use App\Engine\Metrics\MetricsStore;

/** For tests: values last as long as the process, which for a request is not long enough to scrape. */
final class MemoryStore implements MetricsStore
{
    /** @var array<string, float> */
    private array $values = [];

    public function describe(): string
    {
        return 'memory (this process only)';
    }

    public function add(array $deltas): void
    {
        foreach ($deltas as $key => $delta) {
            $this->values[$key] = ($this->values[$key] ?? 0.0) + $delta;
        }
    }

    public function all(): array
    {
        return $this->values;
    }

    public function clear(): void
    {
        $this->values = [];
    }
}
