<?php

declare(strict_types=1);

namespace App\Engine\Metrics;

/**
 * Counters, histograms and gauges, in the Prometheus text format.
 *
 *     $metrics->counter('shop_orders_total', 'Orders placed.', ['channel']);
 *     $metrics->increment('shop_orders_total', ['channel' => 'web']);
 *
 *     $metrics->histogram('shop_checkout_seconds', 'Time to check out.');
 *     $metrics->observe('shop_checkout_seconds', [], $seconds);
 *
 *     $metrics->gauge('shop_carts_open', 'Carts not yet checked out.', [], fn() => [[[], $carts->open()]]);
 *
 * **A metric is declared before it is used**, with its help text and the names
 * of its labels. Recording one that was never declared, or with labels other
 * than the ones declared, throws: a typo in a metric name otherwise becomes a
 * second, silent series that nobody's dashboard reads.
 *
 * **Counters and histograms accumulate in a store**, because the process that
 * records a value has ended by the time Prometheus asks for it. **Gauges are
 * read when the page is scraped** -- the depth of a queue is a fact about now,
 * and the place to learn it is the queue.
 *
 * **Every label value is a series.** Label by what has a few possible values --
 * a route's pattern, a status code, a queue's name -- never by a user id, a raw
 * path or anything a client chooses: each new value is a new series, stored
 * forever and sent on every scrape.
 *
 * Off (metrics.enabled false) means recording does nothing, so a module may
 * record without first asking whether anybody is listening.
 */
final class Metrics
{
    public const CONTENT_TYPE = 'text/plain; version=0.0.4; charset=utf-8';

    /** Prometheus's own defaults, in seconds: 5 ms to 10 s. */
    public const DEFAULT_BUCKETS = [0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1.0, 2.5, 5.0, 10.0];

    private const NAME = '/^[a-zA-Z_:][a-zA-Z0-9_:]*$/';

    private const LABEL = '/^[a-zA-Z_][a-zA-Z0-9_]*$/';

    /** @var array<string, array{type: string, help: string, labels: list<string>, buckets?: list<float>, collect?: \Closure(): iterable<array{0: array<string, string>, 1: float|int}>}> */
    private array $declared = [];

    /** @var array<string, float>|null deltas held back by batch() */
    private ?array $pending = null;

    public function __construct(
        private readonly MetricsStore $store,
        private readonly bool $enabled = true,
    ) {}

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function store(): MetricsStore
    {
        return $this->store;
    }

    // ---- declaring --------------------------------------------------------------

    /** @param list<string> $labels */
    public function counter(string $name, string $help, array $labels = []): self
    {
        return $this->declare($name, 'counter', $help, $labels);
    }

    /**
     * @param list<string>     $labels
     * @param list<float>|null $buckets upper bounds, in the unit observed; +Inf is added
     */
    public function histogram(string $name, string $help, array $labels = [], ?array $buckets = null): self
    {
        $buckets = \array_values(\array_unique(\array_map(\floatval(...), $buckets ?? self::DEFAULT_BUCKETS), \SORT_REGULAR));
        \sort($buckets);

        if ($buckets === [] || \in_array('le', $labels, true)) {
            throw new \InvalidArgumentException(\sprintf('Histogram %s needs at least one bucket, and cannot use "le" as a label.', $name));
        }

        return $this->declare($name, 'histogram', $help, $labels, ['buckets' => $buckets]);
    }

    /**
     * A value read when the page is scraped.
     *
     * @param list<string>                                                    $labels
     * @param \Closure(): iterable<array{0: array<string, string>, 1: float|int}> $collect each item is [labels, value]
     */
    public function gauge(string $name, string $help, array $labels, \Closure $collect): self
    {
        return $this->declare($name, 'gauge', $help, $labels, ['collect' => $collect]);
    }

    public function has(string $name): bool
    {
        return isset($this->declared[$name]);
    }

    // ---- recording --------------------------------------------------------------

    /** @param array<string, string|int> $labels */
    public function increment(string $name, array $labels = [], float $by = 1.0): void
    {
        if (!$this->enabled) {
            return;
        }

        $labels = $this->labels($name, 'counter', $labels);

        if ($by < 0) {
            throw new \InvalidArgumentException(\sprintf('Counter %s can only go up.', $name));
        }

        $this->write([self::key($name, $labels) => $by]);
    }

    /** @param array<string, string|int> $labels */
    public function observe(string $name, array $labels, float $value): void
    {
        if (!$this->enabled) {
            return;
        }

        $labels = $this->labels($name, 'histogram', $labels);
        $deltas = [
            self::key($name . '_count', $labels) => 1.0,
            self::key($name . '_sum', $labels) => $value,
        ];

        // Cumulative, as Prometheus reads them: a value counts in every bucket
        // whose bound it is under. +Inf is the count, and is not stored twice.
        foreach ($this->declared[$name]['buckets'] ?? [] as $bound) {
            if ($value <= $bound) {
                $deltas[self::key($name . '_bucket', [...$labels, 'le' => self::number($bound)])] = 1.0;
            }
        }

        $this->write($deltas);
    }

    /**
     * Record several things as one write to the store.
     *
     * A request's count and its duration land together, which for the file
     * store is one lock instead of two.
     *
     * @param \Closure(self): void $record
     */
    public function batch(\Closure $record): void
    {
        if (!$this->enabled || $this->pending !== null) {
            $record($this);

            return;
        }

        $this->pending = [];

        try {
            $record($this);
            $deltas = $this->pending ?? [];
        } finally {
            $this->pending = null;
        }

        $this->store->add($deltas);
    }

    // ---- exposing ---------------------------------------------------------------

    /** Every declared metric, in the Prometheus text exposition format 0.0.4. */
    public function render(): string
    {
        $stored = [];

        foreach ($this->store->all() as $key => $value) {
            $series = self::parseKey($key);

            if ($series !== null) {
                $stored[$series[0]][] = [$series[1], $value];
            }
        }

        $lines = [];

        foreach ($this->declared as $name => $metric) {
            $lines[] = \sprintf('# HELP %s %s', $name, self::escapeHelp($metric['help']));
            $lines[] = \sprintf('# TYPE %s %s', $name, $metric['type']);

            match ($metric['type']) {
                'counter' => $this->renderSeries($lines, $name, $stored[$name] ?? []),
                'histogram' => $this->renderHistogram($lines, $name, $metric['buckets'] ?? [], $stored),
                default => $this->renderGauge($lines, $name, $metric),
            };
        }

        return $lines === [] ? '' : \implode("\n", $lines) . "\n";
    }

    // ---- internals --------------------------------------------------------------

    /**
     * @param list<string>          $labels
     * @param array<string, mixed>  $extra
     */
    private function declare(string $name, string $type, string $help, array $labels, array $extra = []): self
    {
        if (\preg_match(self::NAME, $name) !== 1) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not a valid metric name.', $name));
        }

        foreach ($labels as $label) {
            if (\preg_match(self::LABEL, $label) !== 1 || \str_starts_with($label, '__')) {
                throw new \InvalidArgumentException(\sprintf('"%s" is not a valid label name for %s.', $label, $name));
            }
        }

        if (isset($this->declared[$name])) {
            $existing = $this->declared[$name];

            if ($existing['type'] !== $type || $existing['labels'] !== $labels) {
                throw new \InvalidArgumentException(\sprintf('Metric %s is already declared as a %s with other labels.', $name, $existing['type']));
            }

            return $this;
        }

        /** @var array{type: string, help: string, labels: list<string>, buckets?: list<float>, collect?: \Closure(): iterable<array{0: array<string, string>, 1: float|int}>} $metric */
        $metric = ['type' => $type, 'help' => $help, 'labels' => $labels, ...$extra];
        $this->declared[$name] = $metric;

        return $this;
    }

    /**
     * The labels given, checked against the declaration and put in its order.
     *
     * @param array<string, string|int> $given
     *
     * @return array<string, string>
     */
    private function labels(string $name, string $type, array $given): array
    {
        $metric = $this->declared[$name] ?? null;

        if ($metric === null || $metric['type'] !== $type) {
            throw new \InvalidArgumentException(\sprintf('No %s named %s has been declared.', $type, $name));
        }

        $names = \array_keys($given);
        $expected = $metric['labels'];
        \sort($names);
        \sort($expected);

        if ($names !== $expected) {
            throw new \InvalidArgumentException(\sprintf(
                '%s takes the labels [%s], not [%s].',
                $name,
                \implode(', ', $metric['labels']),
                \implode(', ', \array_keys($given)),
            ));
        }

        $ordered = [];

        foreach ($metric['labels'] as $label) {
            $ordered[$label] = (string) $given[$label];
        }

        return $ordered;
    }

    /** @param array<string, float> $deltas */
    private function write(array $deltas): void
    {
        if ($this->pending === null) {
            $this->store->add($deltas);

            return;
        }

        foreach ($deltas as $key => $delta) {
            $this->pending[$key] = ($this->pending[$key] ?? 0.0) + $delta;
        }
    }

    /** @param array<string, string> $labels */
    private static function key(string $series, array $labels): string
    {
        return \json_encode([$series, $labels], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
    }

    /** @return array{0: string, 1: array<string, string>}|null */
    private static function parseKey(string $key): ?array
    {
        $decoded = \json_decode($key, true);

        if (!\is_array($decoded) || !\is_string($decoded[0] ?? null) || !\is_array($decoded[1] ?? null)) {
            return null;
        }

        $labels = [];

        foreach ($decoded[1] as $label => $value) {
            if (\is_string($label) && \is_string($value)) {
                $labels[$label] = $value;
            }
        }

        return [$decoded[0], $labels];
    }

    /**
     * @param list<string>                                  $lines
     * @param list<array{0: array<string, string>, 1: float}> $series
     */
    private function renderSeries(array &$lines, string $name, array $series): void
    {
        \usort($series, static fn(array $a, array $b): int => self::labelText($a[0]) <=> self::labelText($b[0]));

        foreach ($series as [$labels, $value]) {
            $lines[] = $name . self::labelText($labels) . ' ' . self::number($value);
        }
    }

    /**
     * Buckets in the order of their bounds, which a sorted key would not give:
     * "10" sorts before "2.5".
     *
     * @param list<string>                                                  $lines
     * @param list<float>                                                   $buckets
     * @param array<string, list<array{0: array<string, string>, 1: float}>> $stored
     */
    private function renderHistogram(array &$lines, string $name, array $buckets, array $stored): void
    {
        $counts = $stored[$name . '_count'] ?? [];
        \usort($counts, static fn(array $a, array $b): int => self::labelText($a[0]) <=> self::labelText($b[0]));

        $values = [];

        foreach (['_bucket', '_sum'] as $suffix) {
            foreach ($stored[$name . $suffix] ?? [] as [$labels, $value]) {
                $values[$suffix . self::labelText($labels)] = $value;
            }
        }

        foreach ($counts as [$labels, $count]) {
            foreach ($buckets as $bound) {
                $bucket = self::labelText([...$labels, 'le' => self::number($bound)]);
                $lines[] = $name . '_bucket' . $bucket . ' ' . self::number($values['_bucket' . $bucket] ?? 0.0);
            }

            $lines[] = $name . '_bucket' . self::labelText([...$labels, 'le' => '+Inf']) . ' ' . self::number($count);
            $lines[] = $name . '_sum' . self::labelText($labels) . ' ' . self::number($values['_sum' . self::labelText($labels)] ?? 0.0);
            $lines[] = $name . '_count' . self::labelText($labels) . ' ' . self::number($count);
        }
    }

    /**
     * @param list<string>         $lines
     * @param array<string, mixed> $metric
     */
    private function renderGauge(array &$lines, string $name, array $metric): void
    {
        $collect = $metric['collect'] ?? null;

        if (!$collect instanceof \Closure) {
            return;
        }

        $series = [];

        foreach ($collect() as $item) {
            [$labels, $value] = $item;
            $series[] = [$this->labels($name, 'gauge', $labels), (float) $value];
        }

        $this->renderSeries($lines, $name, $series);
    }

    /** @param array<string, string> $labels */
    private static function labelText(array $labels): string
    {
        if ($labels === []) {
            return '';
        }

        $pairs = [];

        foreach ($labels as $label => $value) {
            $pairs[] = $label . '="' . \str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], $value) . '"';
        }

        return '{' . \implode(',', $pairs) . '}';
    }

    private static function escapeHelp(string $help): string
    {
        return \str_replace(['\\', "\n"], ['\\\\', '\\n'], $help);
    }

    /** A value as Prometheus writes one: whole numbers without a fraction, the rest as short as round-trips. */
    private static function number(float $value): string
    {
        if (\is_nan($value)) {
            return 'NaN';
        }

        if (\is_infinite($value)) {
            return $value > 0 ? '+Inf' : '-Inf';
        }

        if ($value === \floor($value) && \abs($value) < 1e15) {
            return \sprintf('%.0f', $value);
        }

        return \var_export($value, true);
    }
}
