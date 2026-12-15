<?php

declare(strict_types=1);

namespace App\Engine\Activity;

use App\Engine\Data\DataSource;
use App\Engine\Data\Query;
use App\Engine\Database\SqlSource;
use App\Engine\Workflow\AuditHistory;

final class ActivitySource implements DataSource
{
    /** @param array<string, list<string>> $fields */
    public function __construct(private SqlSource $source, private AuditHistory $history, private string $actor, private array $fields)
    {
        if (\trim($actor) === '') {
            throw new \InvalidArgumentException('An actor is required.');
        }
    }

    public function fetch(Query $query): iterable
    {
        return $this->source->fetch($query);
    }

    public function count(Query $query): int
    {
        return $this->source->count($query);
    }

    public function insert(string $collection, string $key, array $row): int|string|null
    {
        if (!isset($this->fields[$collection])) {
            return $this->source->insert($collection, $key, $row);
        }
        $db = $this->source->connection();

        return $db->transaction(function () use ($db, $collection, $key, $row) {
            $id = $this->source->insert($collection, $key, $row) ?? throw new \LogicException('Missing record identity.');
            $this->history->record($db, $this->actor, 'created', $collection, $id, [], $this->snapshot($collection, $key, $id));

            return $id;
        });
    }

    public function update(string $collection, string $key, int|string $identity, array $changes): int
    {
        return $this->change($collection, $key, $identity, $changes);
    }

    public function delete(string $collection, string $key, int|string $identity): int
    {
        return $this->change($collection, $key, $identity, null);
    }

    /** @param array<string,mixed>|null $changes */
    private function change(string $collection, string $key, int|string $id, ?array $changes): int
    {
        $write = fn(): int => $changes === null ? $this->source->delete($collection, $key, $id) : $this->source->update($collection, $key, $id, $changes);
        if (!isset($this->fields[$collection])) {
            return $write();
        }
        $db = $this->source->connection();

        return $db->transaction(function () use ($db, $collection, $key, $id, $changes, $write): int {
            $before = $this->snapshot($collection, $key, $id, true);
            $count = $write();
            if ($count > 0) {
                $after = $changes === null ? [] : $this->snapshot($collection, $key, $id);
                $this->history->record($db, $this->actor, $changes === null ? 'deleted' : 'updated', $collection, $id, $before, $after);
            }

            return $count;
        });
    }

    /** @return array<string,mixed> */
    private function snapshot(string $collection, string $key, int|string $id, bool $lock = false): array
    {
        $db = $this->source->connection();
        $q = $db->table($collection)->where($key, $id);
        if ($lock && $db->driver() !== 'sqlite') {
            $q = $q->lockForUpdate();
        }

        return \array_intersect_key($q->first() ?? [], \array_flip($this->fields[$collection]));
    }
}
