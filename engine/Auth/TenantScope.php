<?php

declare(strict_types=1);

namespace App\Engine\Auth;

use App\Engine\Cache\Cache;
use App\Engine\Database\Connection;
use App\Engine\Database\Query\QueryBuilder;

/** Explicit scoping for records and resources owned by a verified tenant. */
final class TenantScope
{
    public function __construct(
        public readonly string $id,
        public readonly Identity $actor,
        public readonly string $role,
    ) {
        if (\preg_match('/\A[a-z0-9][a-z0-9_-]{0,63}\z/', $id) !== 1 || $actor->isGuest() || $role === '') {
            throw new \InvalidArgumentException('A tenant scope needs a valid ID, actor, and membership role.');
        }
    }

    public function authorize(Authorizer $authorizer, string $capability): void
    {
        $authorizer->authorize($this->actor->withRoles([$this->role]), $capability, $this);
    }

    public function table(Connection $db, string $table): QueryBuilder
    {
        return $db->table($table)->where('workspace_id', $this->id);
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public function row(array $values): array
    {
        return ['workspace_id' => $this->id] + $values;
    }

    public function cache(Cache $cache): Cache
    {
        return $cache->namespace('workspace-' . \substr(\hash('sha256', $this->id), 0, 32));
    }

    public function path(string $relative): string
    {
        if ($relative === '' || \str_contains($relative, '\\') || \str_contains($relative, "\0")) {
            throw new \InvalidArgumentException('Use a relative path inside the workspace.');
        }
        foreach (\explode('/', $relative) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new \InvalidArgumentException('Use a relative path inside the workspace.');
            }
        }

        return 'workspaces/' . $this->id . '/' . $relative;
    }

    public function idempotencyScope(string $operation): string
    {
        return \hash('sha256', \serialize([$this->id, $this->actor->id, $operation]));
    }

    public function auditId(string $record): string
    {
        return \hash('sha256', \serialize([$this->id, $record]));
    }
}
