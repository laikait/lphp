<?php

declare(strict_types=1);

namespace App\Engine\Metrics\Stores;

use App\Engine\Cache\RedisConnection;
use App\Engine\Metrics\MetricsStore;

/**
 * One Redis hash shared by every machine that uses the same REDIS_URL and
 * REDIS_PREFIX.
 *
 * Every machine adds to the same totals, so any one of them answers a scrape
 * with the totals of all of them. Scrape one instance -- or a load-balanced
 * address -- not each one, or Prometheus counts everything once per instance.
 *
 * A batch is one Lua script, so a scrape never sees a histogram's count
 * without its buckets.
 */
final class RedisStore implements MetricsStore
{
    private const ADD = <<<'LUA'
        for i = 1, #ARGV, 2 do
            redis.call('HINCRBYFLOAT', KEYS[1], ARGV[i], ARGV[i + 1])
        end
        return 1
        LUA;

    public function __construct(private readonly RedisConnection $redis) {}

    public function describe(): string
    {
        return 'redis (shared)';
    }

    public function add(array $deltas): void
    {
        if ($deltas === []) {
            return;
        }

        $arguments = [];

        foreach ($deltas as $key => $delta) {
            $arguments[] = $key;
            $arguments[] = \var_export($delta, true);
        }

        $this->redis->command(['EVAL', self::ADD, '1', $this->key(), ...$arguments]);
    }

    public function all(): array
    {
        $reply = $this->redis->command(['HGETALL', $this->key()]);
        $values = [];

        if (!\is_array($reply)) {
            return [];
        }

        // Predis may hand a hash back flat or already keyed.
        $pairs = \array_is_list($reply) ? \array_chunk($reply, 2) : \array_map(null, \array_keys($reply), $reply);

        foreach ($pairs as $pair) {
            if (\is_string($pair[0] ?? null) && \is_numeric($pair[1] ?? null)) {
                $values[$pair[0]] = (float) $pair[1];
            }
        }

        return $values;
    }

    public function clear(): void
    {
        $this->redis->command(['DEL', $this->key()]);
    }

    private function key(): string
    {
        return $this->redis->key('metrics');
    }
}
