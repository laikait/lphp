<?php

declare(strict_types=1);

namespace App\Engine\Security\Counters;

use App\Engine\Database\Connection;
use App\Engine\Security\Counter;
use App\Engine\Security\CounterStore;
use App\Engine\Workflow\UniqueClaim;

/** @internal First-hit windows shared across application hosts. */
final class DatabaseStore implements CounterStore
{
    public const TABLE = 'laika_rate_counters';

    /** @param \Closure(): Connection $connect */
    public function __construct(private readonly \Closure $connect) {}

    public function describe(): string
    {
        return 'database (shared)';
    }

    public function hit(string $key, int $window): Counter
    {
        $db = ($this->connect)();
        $id = \hash('sha256', $key);

        $query = $db->table(self::TABLE)->where('id', $id);
        for ($attempt = 0; $attempt < 32; ++$attempt) {
            $row = $query->first();
            $now = \time();
            if ($row === null) {
                $expires = $now + \max(1, $window);
                if (UniqueClaim::insert($db, self::TABLE, ['id' => $id, 'hits' => 1, 'expires_at' => $expires])) {
                    return new Counter(1, $expires);
                }
                continue;
            }
            $previous = (int) $row['expires_at'];
            $hits = (int) $row['hits'];
            $counter = $previous <= $now
                ? new Counter(1, $now + \max(1, $window))
                : new Counter($hits + 1, $previous);
            $written = $query->where('hits', $hits)->where('expires_at', $previous)
                ->update(['hits' => $counter->count, 'expires_at' => $counter->expiresAt]);
            if ($written === 1) {
                return $counter;
            }
        }

        throw new \RuntimeException('The shared counter could not be updated under concurrent traffic.');
    }

    public function peek(string $key): ?Counter
    {
        $row = ($this->connect)()->table(self::TABLE)->where('id', \hash('sha256', $key))
            ->where('expires_at', '>', \time())->first();

        return $row === null ? null : new Counter((int) $row['hits'], (int) $row['expires_at']);
    }

    public function clear(string $key): bool
    {
        return ($this->connect)()->table(self::TABLE)->where('id', \hash('sha256', $key))->delete() > 0;
    }

    public function flush(): bool
    {
        ($this->connect)()->table(self::TABLE)->deleteAll();

        return true;
    }

    public function prune(): int
    {
        return ($this->connect)()->table(self::TABLE)->where('expires_at', '<=', \time())->delete();
    }
}
