<?php

declare(strict_types=1);

namespace App\Engine\Workflow;

use App\Engine\Database\Connection;
use App\Engine\Error\FrameworkException;
use App\Engine\Logging\Context;

/** Audit records commit or roll back with the change they describe. */
final class AuditHistory
{
    public const TABLE = 'audit_history';

    public function __construct(private readonly Context $context = new Context()) {}

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    public function record(Connection $db, string $actor, string $action, string $entity, int|string $entityId, array $before = [], array $after = []): string
    {
        if (!$db->inTransaction()) {
            throw new FrameworkException('Record audit history inside the transaction that writes the change.');
        }

        $id = \bin2hex(\random_bytes(16));
        $db->table(self::TABLE)->insert([
            'id' => $id,
            'actor' => $actor,
            'action' => $action,
            'entity' => $entity,
            'entity_id' => (string) $entityId,
            'occurred_at' => \time(),
            'before_data' => \json_encode($this->context->normalise($before), \JSON_THROW_ON_ERROR),
            'after_data' => \json_encode($this->context->normalise($after), \JSON_THROW_ON_ERROR),
        ]);

        return $id;
    }

    /** @return list<array<string, mixed>> */
    public function forEntity(Connection $db, string $entity, int|string $id, int $limit = 100): array
    {
        return $db->table(self::TABLE)->where('entity', $entity)->where('entity_id', (string) $id)
            ->orderByDesc('occurred_at')->orderByDesc('id')->limit(\max(1, \min(1000, $limit)))->get();
    }
}
