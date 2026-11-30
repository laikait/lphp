<?php

declare(strict_types=1);

namespace App\Engine\Cache;

/** @internal Shared, optional Redis connection for coordination stores. */
final class RedisConnection
{
    /** @var (\Closure(list<string>, bool&): mixed)|null */
    private ?\Closure $send = null;

    public function __construct(#[\SensitiveParameter] private readonly string $url, private readonly string $prefix)
    {
        if (!\preg_match('~\Arediss?://[^\s]+\z~i', $url)) {
            throw new \InvalidArgumentException('Set REDIS_URL to a redis:// or rediss:// endpoint for the selected Redis backend.');
        }
        if (!\preg_match('/\A[A-Za-z0-9:._-]+\z/', $prefix)) {
            throw new \InvalidArgumentException('REDIS_PREFIX must be nonempty and contain only letters, numbers, colons, dots, underscores, or hyphens.');
        }
    }

    public function key(string $suffix): string
    {
        return \rtrim($this->prefix, ':') . ':' . $suffix;
    }

    /** @param list<string> $arguments */
    public function command(array $arguments): mixed
    {
        $send = $this->send ??= $this->connect();
        try {
            $failed = false;
            $result = $send($arguments, $failed);
        } catch (\Exception) {
            throw new \RuntimeException('The configured Redis coordination store is unavailable.');
        }
        if ($failed) {
            throw new \RuntimeException('Redis rejected a coordination-store command. Check the credentials and permissions.');
        }

        return $result;
    }

    /** @return iterable<string> */
    public function keys(string $prefix): iterable
    {
        $cursor = '0';
        do {
            $reply = $this->command(['SCAN', $cursor, 'MATCH', $prefix . '*', 'COUNT', '100']);
            if (!\is_array($reply) || (!\is_string($reply[0] ?? null) && !\is_int($reply[0] ?? null)) || !\is_array($reply[1] ?? null)) {
                throw new \RuntimeException('Redis returned an invalid key scan.');
            }
            $cursor = (string) $reply[0];
            foreach ($reply[1] as $key) {
                if (\is_string($key) && \str_starts_with($key, $prefix)) {
                    yield $key;
                }
            }
        } while ($cursor !== '0');
    }

    /** @return \Closure(list<string>, bool&): mixed */
    private function connect(): \Closure
    {
        $class = 'Predis\\Client';
        if (!\class_exists($class)) {
            throw new \RuntimeException('Install predis/predis with Composer to use the Redis coordination backend.');
        }
        try {
            $client = new $class($this->url);
        } catch (\Exception) {
            throw new \RuntimeException('The configured Redis endpoint is invalid or unavailable.');
        }

        $send = [$client, 'executeRaw'];
        if (!\is_callable($send)) {
            throw new \RuntimeException('The installed Predis client does not support raw Redis commands.');
        }

        return static function (array $arguments, bool &$failed) use ($send): mixed {
            return $send($arguments, $failed);
        };
    }
}
