<?php

declare(strict_types=1);

namespace App\Engine\Settings;

use App\Engine\Cache\Cache;
use App\Engine\Config\Config;
use App\Engine\Database\ConnectionManager;

final class Settings
{
    public function __construct(private Config $config, private ConnectionManager $connections, private Cache $cache) {}

    public function get(string $key, mixed $default = null): mixed
    {
        $id = $this->id($key);
        if ($this->config->has('settings.overrides.' . $key)) {
            return $this->config->get('settings.overrides.' . $key);
        }
        $db = $this->connections->connection();
        $read = static fn(): array => $db->table('engine_settings')->where('id', $id)->first() ?? [];
        $row = $db->inTransaction() ? $read() : $this->cache->namespace('settings')->remember($id, $read, 60);

        return \is_array($row) && \is_string($row['payload'] ?? null) ? \json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR) : $default;
    }

    public function set(string $key, mixed $value): void
    {
        $id = $this->id($key);
        $json = \json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        $this->write($id, $key, $json);
    }

    public function forget(string $key): void
    {
        $this->write($this->id($key), $key, null);
    }

    private function write(string $id, string $key, ?string $json): void
    {
        $db = $this->connections->connection();
        if ($db->inTransaction()) {
            throw new \LogicException('Write cached settings after commit.');
        }
        $table = $db->table('engine_settings');
        if ($json === null) {
            $table->where('id', $id)->delete();
        } else {
            $table->upsert([['id' => $id, 'setting_name' => $key, 'payload' => $json]], ['id'], ['payload']);
        }
        $this->cache->namespace('settings')->delete($id);
    }

    private function id(string $key): string
    {
        if (!$this->config->bool('settings.enabled')) {
            throw new \LogicException('Enable settings and run migrations first.');
        }
        if (\strlen($key) > 191 || !\preg_match('/^[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*$/D', $key)) {
            throw new \InvalidArgumentException('Invalid setting name.');
        }

        return \hash('sha256', $key);
    }
}
