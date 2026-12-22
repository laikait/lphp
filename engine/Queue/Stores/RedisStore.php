<?php

declare(strict_types=1);

namespace App\Engine\Queue\Stores;

use App\Engine\Cache\RedisConnection;
use App\Engine\Queue\QueuedJob;
use App\Engine\Queue\QueueStore;

/**
 * A queue in Redis, for more than one machine without an application database.
 *
 * Layout, every key under the shared REDIS_PREFIX:
 *
 *   queue:job:<id>             a hash, one job's envelope
 *   queue:waiting:<hex queue>  a sorted set of job ids, scored by when each may
 *                              next be reserved: availableAt while it waits,
 *                              reservedUntil while a worker holds it
 *   queue:queues               a set of the queue names that hold anything
 *   queue:failed               a sorted set of failed job ids, scored by when
 *                              they failed; their hashes stay under queue:job
 *
 * **Reserving is one Lua script**, and that is the whole of the atomicity
 * argument: Redis runs a script to completion before any other command, so two
 * workers asking at once are served one after the other, and the second sees
 * the first's claim. The script takes the lowest-scored id whose score has
 * passed, counts the attempt, stamps a fresh reservation token and rescores the
 * id to reservedUntil. A reservation therefore expires by itself: once its
 * score has passed it is the next job due, with its attempts intact.
 *
 * Every change a worker makes afterwards -- acknowledge, release, fail -- is a
 * script that first checks the job still carries that worker's token and that
 * the reservation has not lapsed, so a worker that outlived its reservation
 * cannot touch the job somebody else has since taken.
 *
 * Time is this machine's clock, passed into each script, as the database store
 * uses the clock of whichever machine runs the query. Keep the workers' clocks
 * in sync, as any queue shared between machines requires.
 *
 * Redis must keep what it is given: a server with an eviction policy other than
 * noeviction, or without persistence, can lose queued jobs.
 */
final class RedisStore implements QueueStore
{
    private const OWNS = <<<'LUA'
        local function owns(key, token, now)
            local held = redis.call('HMGET', key, 'reservation', 'reservedUntil')
            local held_until = tonumber(held[2])
            return held[1] == token and held_until ~= nil and held_until > now
        end
        LUA;

    /** KEYS: job, waiting/failed set, queues set. ARGV: score, id, queue name or '' (failed), field/value pairs. */
    private const PUSH = <<<'LUA'
        redis.call('DEL', KEYS[1])
        redis.call('HSET', KEYS[1], unpack(ARGV, 4))
        redis.call('ZADD', KEYS[2], ARGV[1], ARGV[2])
        if ARGV[3] ~= '' then redis.call('SADD', KEYS[3], ARGV[3]) end
        return 1
        LUA;

    /** KEYS: waiting. ARGV: now, seconds, token, job key prefix. */
    private const RESERVE = <<<'LUA'
        local now = tonumber(ARGV[1])
        for _ = 1, 100 do
            local ids = redis.call('ZRANGEBYSCORE', KEYS[1], '-inf', now, 'LIMIT', 0, 1)
            if #ids == 0 then return false end
            local id = ids[1]
            local key = ARGV[4] .. id
            if redis.call('EXISTS', key) == 1 then
                local held_until = now + tonumber(ARGV[2])
                redis.call('HINCRBY', key, 'attempts', 1)
                redis.call('HSET', key, 'reservedUntil', held_until, 'reservation', ARGV[3])
                redis.call('ZADD', KEYS[1], held_until, id)
                return redis.call('HGETALL', key)
            end
            -- An id whose hash is gone; drop it and look again.
            redis.call('ZREM', KEYS[1], id)
        end
        return false
        LUA;

    /** KEYS: job, waiting, queues set. ARGV: id, token, now, queue name. */
    private const ACKNOWLEDGE = self::OWNS . <<<'LUA'

        if not owns(KEYS[1], ARGV[2], tonumber(ARGV[3])) then return 0 end
        redis.call('DEL', KEYS[1])
        redis.call('ZREM', KEYS[2], ARGV[1])
        if redis.call('ZCARD', KEYS[2]) == 0 then redis.call('SREM', KEYS[3], ARGV[4]) end
        return 1
        LUA;

    /** KEYS: job, waiting. ARGV: id, token, now, attempts, availableAt, error ('' with flag '0' for none), flag. */
    private const RELEASE = self::OWNS . <<<'LUA'

        if not owns(KEYS[1], ARGV[2], tonumber(ARGV[3])) then return 0 end
        redis.call('HSET', KEYS[1], 'attempts', ARGV[4], 'availableAt', ARGV[5])
        redis.call('HDEL', KEYS[1], 'reservedUntil', 'reservation')
        if ARGV[7] == '1' then redis.call('HSET', KEYS[1], 'error', ARGV[6]) else redis.call('HDEL', KEYS[1], 'error') end
        redis.call('ZADD', KEYS[2], ARGV[5], ARGV[1])
        return 1
        LUA;

    /** KEYS: job, waiting, queues set, failed. ARGV: id, token, now, attempts, error, error flag, queue name. */
    private const FAIL = self::OWNS . <<<'LUA'

        if not owns(KEYS[1], ARGV[2], tonumber(ARGV[3])) then return 0 end
        redis.call('HSET', KEYS[1], 'attempts', ARGV[4])
        redis.call('HDEL', KEYS[1], 'reservedUntil', 'reservation')
        if ARGV[6] == '1' then redis.call('HSET', KEYS[1], 'error', ARGV[5]) else redis.call('HDEL', KEYS[1], 'error') end
        redis.call('ZREM', KEYS[2], ARGV[1])
        if redis.call('ZCARD', KEYS[2]) == 0 then redis.call('SREM', KEYS[3], ARGV[7]) end
        redis.call('ZADD', KEYS[4], ARGV[3], ARGV[1])
        return 1
        LUA;

    /** KEYS: failed, job. ARGV: id. */
    private const FORGET = <<<'LUA'
        if redis.call('ZREM', KEYS[1], ARGV[1]) == 1 then redis.call('DEL', KEYS[2]) end
        return 1
        LUA;

    /** KEYS: waiting, queues set. ARGV: job key prefix, queue name. */
    private const CLEAR = <<<'LUA'
        for _, id in ipairs(redis.call('ZRANGE', KEYS[1], 0, -1)) do
            redis.call('DEL', ARGV[1] .. id)
        end
        redis.call('DEL', KEYS[1])
        redis.call('SREM', KEYS[2], ARGV[2])
        return 1
        LUA;

    public function __construct(private readonly RedisConnection $redis) {}

    public function describe(): string
    {
        return 'redis (shared)';
    }

    public function push(QueuedJob $job): bool
    {
        return $this->script(self::PUSH, [$this->jobKey($job->id), $this->waiting($job->queue), $this->queuesKey()], [
            (string) $job->availableAt, $job->id, $job->queue, ...$this->fields($job),
        ]) === 1;
    }

    public function reserve(string $queue, int $seconds): ?QueuedJob
    {
        $reply = $this->script(self::RESERVE, [$this->waiting($queue)], [
            (string) \time(), (string) \max(0, $seconds), \bin2hex(\random_bytes(16)), $this->jobKey(''),
        ]);

        return \is_array($reply) ? $this->job($reply) : null;
    }

    public function acknowledge(QueuedJob $job): bool
    {
        if ($job->reservation === null) {
            return false;
        }

        return $this->script(self::ACKNOWLEDGE, [$this->jobKey($job->id), $this->waiting($job->queue), $this->queuesKey()], [
            $job->id, $job->reservation, (string) \time(), $job->queue,
        ]) === 1;
    }

    public function release(QueuedJob $job): bool
    {
        if ($job->reservation === null) {
            return false;
        }

        return $this->script(self::RELEASE, [$this->jobKey($job->id), $this->waiting($job->queue)], [
            $job->id, $job->reservation, (string) \time(), (string) $job->attempts, (string) $job->availableAt,
            $job->error ?? '', $job->error === null ? '0' : '1',
        ]) === 1;
    }

    public function fail(QueuedJob $job): bool
    {
        if ($job->reservation === null) {
            // A job that failed before being queued is recorded separately.
            return $this->script(self::PUSH, [$this->jobKey($job->id), $this->failedKey(), $this->queuesKey()], [
                (string) \time(), $job->id, '', ...$this->fields($job),
            ]) === 1;
        }

        return $this->script(self::FAIL, [$this->jobKey($job->id), $this->waiting($job->queue), $this->queuesKey(), $this->failedKey()], [
            $job->id, $job->reservation, (string) \time(), (string) $job->attempts,
            $job->error ?? '', $job->error === null ? '0' : '1', $job->queue,
        ]) === 1;
    }

    public function failed(): array
    {
        $ids = $this->redis->command(['ZRANGE', $this->failedKey(), '0', '-1']);
        $jobs = [];

        foreach (\is_array($ids) ? $ids : [] as $id) {
            $reply = \is_string($id) ? $this->redis->command(['HGETALL', $this->jobKey($id)]) : null;
            $job = \is_array($reply) ? $this->job($reply) : null;

            if ($job !== null) {
                $jobs[] = $job;
            }
        }

        return $jobs;
    }

    public function forget(string $id): bool
    {
        $this->script(self::FORGET, [$this->failedKey(), $this->jobKey($id)], [$id]);

        return true;
    }

    public function size(string $queue): int
    {
        $size = $this->redis->command(['ZCARD', $this->waiting($queue)]);

        return \is_int($size) ? $size : 0;
    }

    public function queues(): array
    {
        $names = $this->redis->command(['SMEMBERS', $this->queuesKey()]);
        $queues = [];

        foreach (\is_array($names) ? $names : [] as $name) {
            if (\is_string($name) && $this->size($name) > 0) {
                $queues[] = $name;
            }
        }

        \sort($queues, \SORT_STRING);

        return $queues;
    }

    public function clear(?string $queue = null): bool
    {
        if ($queue === null) {
            $names = $this->redis->command(['SMEMBERS', $this->queuesKey()]);

            foreach (\is_array($names) ? $names : [] as $name) {
                if (\is_string($name)) {
                    $this->clear($name);
                }
            }

            return true;
        }

        $this->script(self::CLEAR, [$this->waiting($queue), $this->queuesKey()], [$this->jobKey(''), $queue]);

        return true;
    }

    /**
     * @param list<string> $keys
     * @param list<string> $arguments
     */
    private function script(string $script, array $keys, array $arguments): mixed
    {
        return $this->redis->command(['EVAL', $script, (string) \count($keys), ...$keys, ...$arguments]);
    }

    /** @return list<string> field/value pairs for HSET; a null is a field left out */
    private function fields(QueuedJob $job): array
    {
        $pairs = [];

        foreach ($job->toArray() as $field => $value) {
            if (\is_int($value) || \is_string($value)) {
                $pairs[] = $field;
                $pairs[] = (string) $value;
            }
        }

        return $pairs;
    }

    /** @param array<array-key, mixed> $reply a flat HGETALL reply, or one Predis already keyed */
    private function job(array $reply): ?QueuedJob
    {
        $data = [];

        if (\array_is_list($reply)) {
            for ($i = 0; $i + 1 < \count($reply); $i += 2) {
                if (\is_string($reply[$i])) {
                    $data[$reply[$i]] = $reply[$i + 1];
                }
            }
        } else {
            $data = $reply;
        }

        foreach (['attempts', 'availableAt', 'reservedUntil', 'createdAt'] as $integer) {
            if (isset($data[$integer]) && \is_numeric($data[$integer])) {
                $data[$integer] = (int) $data[$integer];
            }
        }

        return QueuedJob::fromArray($data);
    }

    private function jobKey(string $id): string
    {
        return $this->redis->key('queue:job:' . $id);
    }

    private function waiting(string $queue): string
    {
        return $this->redis->key('queue:waiting:' . \bin2hex($queue));
    }

    private function queuesKey(): string
    {
        return $this->redis->key('queue:queues');
    }

    private function failedKey(): string
    {
        return $this->redis->key('queue:failed');
    }
}
