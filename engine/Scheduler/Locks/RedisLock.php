<?php

declare(strict_types=1);

namespace App\Engine\Scheduler\Locks;

use App\Engine\Cache\RedisConnection;
use App\Engine\Scheduler\ScheduleHistory;
use App\Engine\Scheduler\SharedScheduleLock;

/** @internal Redis overlap leases and independent one-day occurrence claims. */
final class RedisLock implements SharedScheduleLock, ScheduleHistory
{
    private const RELEASE = <<<'LUA'
        if redis.call('GET', KEYS[1]) == ARGV[1] then return redis.call('DEL', KEYS[1]) end
        return 0
        LUA;

    public function __construct(private readonly RedisConnection $redis) {}

    public function describe(): string
    {
        return 'redis (shared)';
    }

    public function acquire(string $key, int $seconds, ?string $owner = null): bool
    {
        return $this->redis->command(['SET', $this->key($key), $owner ?? '', 'NX', 'EX', (string) \max(1, $seconds)]) === 'OK';
    }

    public function claimOccurrence(string $key, int $minute): bool
    {
        $expires = ($minute + 1440) * 60;

        return $expires > \time() && $this->redis->command([
            'SET', $this->redis->key('occurrence:' . \hash('sha256', $key . "\0" . $minute)), '1',
            'NX', 'EX', (string) \max(1, $expires - \time()),
        ]) === 'OK';
    }

    public function release(string $key, ?string $owner = null): bool
    {
        $redisKey = $this->key($key);

        return $this->redis->command($owner === null ? ['DEL', $redisKey] : ['EVAL', self::RELEASE, '1', $redisKey, $owner]) === 1;
    }

    public function heldUntil(string $key): ?int
    {
        $ttl = $this->redis->command(['PTTL', $this->key($key)]);

        return \is_int($ttl) && $ttl >= 0 ? \time() + \max(1, (int) \ceil($ttl / 1000)) : null;
    }

    public function lastRun(string $key): ?int
    {
        $value = $this->redis->command(['GET', $this->redis->key('history:' . \bin2hex($key))]);

        return \is_string($value) && \ctype_digit($value) ? (int) $value : null;
    }

    public function recordRun(string $key, int $time): void
    {
        $this->redis->command(['SET', $this->redis->key('history:' . \bin2hex($key)), (string) $time]);
    }

    public function held(): array
    {
        $prefix = $this->redis->key('schedule:');
        $keys = [];
        foreach ($this->redis->keys($prefix) as $key) {
            $suffix = \substr($key, \strlen($prefix));
            if (\ctype_xdigit($suffix) && \strlen($suffix) % 2 === 0 && ($name = \hex2bin($suffix)) !== false && $this->heldUntil($name) !== null) {
                $keys[$name] = $name;
            }
        }
        \sort($keys, \SORT_STRING);

        return $keys;
    }

    private function key(string $key): string
    {
        return $this->redis->key('schedule:' . \bin2hex($key));
    }
}
