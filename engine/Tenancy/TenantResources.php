<?php

declare(strict_types=1);

namespace App\Engine\Tenancy;

use App\Engine\Auth\TenantContext;
use App\Engine\Config\Config;
use App\Engine\Database\Connection;
use App\Engine\Database\ConnectionManager;
use App\Engine\Database\Query\QueryBuilder;
use App\Engine\Storage\Storage;

final class TenantResources
{
    public function __construct(private TenantContext $context, private Config $config, private ConnectionManager $connections, private Storage $storage) {}

    public function connection(): Connection
    {
        return $this->connections->connection($this->resource('connection'));
    }

    public function table(string $table): QueryBuilder
    {
        return $this->context->require()->table($this->connection(), $table);
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return $this->config->get('tenants.' . $this->context->require()->id . '.settings.' . $key, $default);
    }

    public function put(string $path, string $contents): void
    {
        $this->storage->disk($this->resource('disk'))->put($this->context->require()->path($path), $contents);
    }

    public function get(string $path): string
    {
        return $this->storage->disk($this->resource('disk'))->get($this->context->require()->path($path));
    }

    private function resource(string $key): string
    {
        $name = $this->config->string('tenants.' . $this->context->require()->id . '.' . $key);
        if (!$name) {
            throw new \LogicException('Missing tenant resource ' . $key);
        }

        return $name;
    }
}
