# Shared rate limits and scheduler locks

LPHP uses files by default. A single server needs neither Redis nor SQL for
rate limits or scheduled tasks. A multi-server deployment can share either
store independently. For instance, web nodes can count requests in Redis
while scheduler nodes hold locks in SQL.

| Purpose | PHP setting | Environment | Default |
|---|---|---|---|
| Rate-limit backend | `security.counters` | `SECURITY_COUNTERS` | `file` |
| SQL counter connection | `security.counters_connection` | `SECURITY_COUNTERS_CONNECTION` | Default database |
| Scheduler lock backend | `scheduler.lock` | `SCHEDULER_LOCK` | `file` |
| SQL scheduler connection | `scheduler.lock_connection` | `SCHEDULER_LOCK_CONNECTION` | Default database |
| Scheduler overlap lease, in seconds | `scheduler.lock_ttl` | `SCHEDULER_LOCK_TTL` | 3600 |
| Redis endpoint | `redis.url` | `REDIS_URL` | Unset |
| Redis key prefix | `redis.prefix` | `REDIS_PREFIX` | `lphp` |

| Value | Where state lives | When to use it |
|---|---|---|
| `file` | `system/Security` and `system/Schedule` | A single web node or scheduler host |
| `database` | SQL on the selected connection | Hosts that share one writable SQL database per store |
| `redis` | Redis at the selected endpoint and prefix | Hosts that share one writable Redis endpoint |
| `memory` or `array` | Current PHP process | Tests and development fixtures |

## Redis without an application database

Install the optional client in the application on every node that uses the
Redis backend.

```bash
composer require predis/predis:^3.0
```

Set the same URL, database number, and prefix on all nodes of the same
deployment. Use a different prefix for each environment or application.
Redis supports both `redis://` and `rediss://` URLs. Use a writable Redis 6+
endpoint, a dedicated prefix, and an eviction policy that preserves coordination
keys. Supply any credentials through the environment or a secret manager.
See the client documentation for URL syntax. [Predis connection options](https://github.com/predis/predis#connecting-to-redis)

```dotenv
SECURITY_COUNTERS=redis
SCHEDULER_LOCK=redis
REDIS_URL=redis://127.0.0.1:6379/0
REDIS_PREFIX=shop:production
SCHEDULER_TIMEZONE=UTC
```

Redis expires counter windows, overlap leases, and minute claims automatically.
These settings configure counters and scheduler locks only. Sessions, queues,
cache, and storage have their own settings; `QUEUE_STORE=redis` reuses the same
`REDIS_URL` and `REDIS_PREFIX` (see [Queue](../reference/queue.md#the-stores)).

## Shared SQL

Define the SQL connection in `config/database.php` or set `DB_DSN`,
`DB_USERNAME`, and `DB_PASSWORD` for the default connection. Leave each
connection value empty to use that default.

```dotenv
SECURITY_COUNTERS=database
SECURITY_COUNTERS_CONNECTION=coordination
SCHEDULER_LOCK=database
SCHEDULER_LOCK_CONNECTION=coordination
SCHEDULER_LOCK_TTL=3600
SCHEDULER_TIMEZONE=UTC
```

The example uses a named connection. Add it alongside existing connections
in `config/database.php`. Use the same writable database on each host.
SQLite is useful for local development.

```php
<?php

use App\Engine\Config\Env;

return [
    'connections' => [
        'coordination' => [
            'dsn' => Env::string('COORDINATION_DSN'),
            'username' => Env::string('COORDINATION_DB_USER'),
            'password' => Env::string('COORDINATION_DB_PASSWORD'),
        ],
    ],
];
```

The three `COORDINATION_*` variables in this example are defined by this
application config file. For example, use a DSN such as
`mysql:host=db.internal;port=3306;dbname=shop_coordination;charset=utf8mb4`.

```bash
php laika migrate --connection=coordination
php laika migrate:status --connection=coordination
```

For the default connection, omit `--connection`. If the backends use different
connections, migrate each. LPHP creates `laika_rate_counters` on the counter
connection and `laika_schedule_locks` on the scheduler connection. Other
enabled migrations follow their usual connection rules. Share the same schema
and table prefix among nodes that coordinate with each other. To remove expired
SQL counters, run `php laika security:counters-prune` regularly. SQL scheduler
minute claims are retired as subsequent claims are taken.

## PHP configuration files

Each file returns the keys for its namespace. These files are optional when
you set the environment variables above. A config file value overrides the
built-in value derived from the environment.

```php
<?php

// config/security.php
return [
    'counters' => 'database',
    'counters_connection' => 'coordination',
];
```

```php
<?php

// config/scheduler.php
return [
    'lock' => 'redis',
    'lock_connection' => null, // used only for database locks
    'lock_ttl' => 3600,
    'timezone' => 'UTC',
];
```

```php
<?php

// config/redis.php
return [
    'url' => \App\Engine\Config\Env::string('REDIS_URL'),
    'prefix' => 'shop:production',
];
```

Deploy the configuration to each node, refresh any cached config, and run
`php laika security:check --verbose` and `php laika schedule:list`. The
security check probes shared counter writes. The schedule listing reads the
configured lock store even when there are no schedules. A configured store
failure surfaces as an error. The framework keeps using the selected backend
until the configuration changes.

An unrecognized backend value stops bootstrap and names the setting to
correct. Omitting the setting uses the file backend.

## How shared scheduling behaves

- The scheduler acquires an owner-token overlap lease before running a task
  when overlap protection is enabled. Choose a lease longer than the task's
  maximum runtime. A stale process cannot release its successor's lease.
- Both shared backends retain an automatic claim per task ID and absolute UTC
  minute for roughly 24 hours. A second cron invocation in that minute skips
  the task even if the first invocation already finished. A task may permit
  overlap across different minutes without disabling the minute claim.
- `schedule:run --id=<id> --force` bypasses the minute claim and honors the
  task's overlap setting. `schedule:unlock --id=<id>` clears the overlap
  lease only.
- A runner that crashes after claiming a minute may skip that occurrence.
  Redis eviction, data loss, or a failover that loses a claim can permit a
  duplicate. Scheduled side effects that must be durable should be idempotent.
  Use synchronized clocks, consistent task IDs, and the same scheduling time
  zone on all runners.
- With the file backend, designate one cron or systemd scheduler host.
