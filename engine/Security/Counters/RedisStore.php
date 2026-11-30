<?php

declare(strict_types=1);

namespace App\Engine\Security\Counters;

use App\Engine\Cache\RedisConnection;
use App\Engine\Security\Counter;
use App\Engine\Security\CounterStore;

/** @internal Redis counter values and their first-hit windows are read atomically. */
final class RedisStore implements CounterStore
{
    private const WINDOW = <<<'LUA'
        local values = redis.call('HMGET', KEYS[1], 'hits', 'expires')
        local count, expires = values[1], values[2]
        if ARGV[1] == 'hit' then
            if count then
                count = redis.call('HINCRBY', KEYS[1], 'hits', 1)
            else
                local now = redis.call('TIME')
                expires = tonumber(now[1]) + tonumber(ARGV[2])
                redis.call('HSET', KEYS[1], 'hits', 1, 'expires', expires)
                redis.call('EXPIREAT', KEYS[1], expires)
                count = 1
            end
        end
        if not count then return false end
        return {tonumber(count), tonumber(expires)}
        LUA;

    public function __construct(private readonly RedisConnection $redis) {}

    public function describe(): string
    {
        return 'redis (shared)';
    }

    public function hit(string $key, int $window): Counter
    {
        return $this->window($key, 'hit', $window) ?? throw new \RuntimeException('Redis did not return the incremented counter.');
    }

    public function peek(string $key): ?Counter
    {
        return $this->window($key, 'peek', 1);
    }

    public function clear(string $key): bool
    {
        return $this->redis->command(['DEL', $this->key($key)]) === 1;
    }

    public function flush(): bool
    {
        foreach ($this->redis->keys($this->redis->key('rate:')) as $key) {
            $this->redis->command(['DEL', $key]);
        }

        return true;
    }

    private function window(string $key, string $operation, int $seconds): ?Counter
    {
        $result = $this->redis->command(['EVAL', self::WINDOW, '1', $this->key($key), $operation, (string) \max(1, $seconds)]);
        if ($result === null || $result === false) {
            return null;
        }
        if (!\is_array($result) || !\is_int($result[0] ?? null) || !\is_int($result[1] ?? null)) {
            throw new \RuntimeException('Redis returned an invalid rate counter.');
        }

        return new Counter($result[0], $result[1]);
    }

    private function key(string $key): string
    {
        return $this->redis->key('rate:' . \hash('sha256', $key));
    }
}
