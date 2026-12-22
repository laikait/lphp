<?php

declare(strict_types=1);

namespace App\Engine\Outbox;

use App\Engine\Database\Connection;
use App\Engine\Queue\Job;
use App\Engine\Queue\Queue;
use App\Engine\Queue\QueuedJob;
use App\Engine\Queue\QueueException;
use App\Engine\Queue\QueueStore;
use App\Engine\Queue\Stores\DatabaseStore;
use App\Engine\Queue\Stores\MemoryStore;

/**
 * Records a job alongside the business change that needs it. A separate process
 * claims committed records and transfers them to the configured queue.
 */
final class Outbox
{
    public const TABLE = 'outbox_jobs';

    private const CLAIM_SECONDS = 300;

    private const RETRY_SECONDS = 60;

    public function __construct(
        private readonly Queue $queue,
        private readonly bool $enabled,
    ) {}

    /** The connection must be the one writing the business change. */
    public function record(Connection $connection, Job $job, ?string $queue = null, int $delay = 0): string
    {
        if (!$connection->inTransaction()) {
            throw new OutboxException('Record an outbox job inside the transaction that writes the business change.');
        }

        $outbox = $this->store($connection);
        $message = $this->queue->prepare($job, $queue, $delay);

        try {
            $outbox->push($message);
        } catch (QueueException $error) {
            throw self::missingTable($connection, $error);
        }

        return $message->id;
    }

    /** Transfer up to $limit due jobs and return the number transferred. */
    public function relay(Connection $connection, int $limit = 100): int
    {
        return $this->drain($connection, $limit, null);
    }

    /** Retry one deferred job immediately. An active reservation still takes precedence. */
    public function retry(Connection $connection, string $id): bool
    {
        return $this->drain($connection, 1, $id) === 1;
    }

    /** @return array{pending: int, oldest_at: ?int, recent_errors: list<array<string, mixed>>} */
    public function status(Connection $connection): array
    {
        $this->store($connection);
        $pending = $connection->table(self::TABLE)->whereNull('failed_at');
        $oldest = $pending->min('created_at');

        return [
            'pending' => $pending->count(),
            'oldest_at' => \is_numeric($oldest) ? (int) $oldest : null,
            'recent_errors' => $pending->whereNotNull('error')->select('id', 'queue', 'attempts', 'available_at', 'error')
                ->orderByDesc('available_at')->orderByDesc('id')->limit(10)->get(),
        ];
    }

    private function drain(Connection $connection, int $limit, ?string $retryId): int
    {
        if ($limit < 1) {
            throw new OutboxException('The relay limit must be positive.');
        }

        if ($connection->inTransaction()) {
            throw new OutboxException('Run the outbox relay outside a transaction.');
        }

        $outbox = $this->store($connection);
        $target = $this->queue->store();

        if ($target instanceof MemoryStore) {
            throw new OutboxException('The outbox cannot relay to a queue that disappears when the process exits.');
        }

        $destination = $target instanceof DatabaseStore ? $target->connection() : null;

        if ($destination?->inTransaction()) {
            throw new OutboxException('Run the outbox relay outside a transaction on the destination queue connection.');
        }

        $sameConnection = $destination === $connection;
        $relayed = 0;

        while ($relayed < $limit) {
            $transferred = $sameConnection
                ? $connection->transaction(fn(): bool|\Throwable => $this->transfer($outbox, $target, true, $retryId), retries: 2)
                : $this->transfer($outbox, $target, false, $retryId);

            if ($transferred instanceof \Throwable) {
                throw $transferred;
            }

            if (!$transferred) {
                break;
            }

            ++$relayed;
        }

        return $relayed;
    }

    private function store(Connection $connection): DatabaseStore
    {
        if (!$this->enabled) {
            throw new OutboxException('Enable the outbox with OUTBOX_ENABLED=true, then run php laika migrate.');
        }

        return new DatabaseStore(static fn(): Connection => $connection, self::TABLE);
    }

    private function transfer(DatabaseStore $outbox, QueueStore $target, bool $sameConnection, ?string $retryId): bool|\Throwable
    {
        try {
            $message = $outbox->reserveNext(self::CLAIM_SECONDS, retryId: $retryId);
        } catch (QueueException $error) {
            throw self::missingTable($outbox->connection(), $error);
        }

        if ($message === null) {
            return false;
        }

        // Relay attempts belong to the outbox. The worker starts with a fresh
        // attempt count and receives the same ID, sealed payload and trace.
        $job = new QueuedJob(
            id: $message->id,
            queue: $message->queue,
            class: $message->class,
            payload: $message->payload,
            availableAt: $retryId === null ? $message->availableAt : \time(),
            createdAt: $message->createdAt,
            correlationId: $message->correlationId,
            traceParent: $message->traceParent,
        );

        $handoff = static function () use ($sameConnection, $target, $job, $outbox, $message): void {
            $alreadyQueued = !$sameConnection && $target instanceof DatabaseStore && $target->contains($job->id);

            if (!$alreadyQueued && !$target->push($job)) {
                throw new OutboxException('The queue declined the job.');
            }

            if (!$outbox->acknowledge($message)) {
                throw new OutboxException('The relay lost its reservation before it could acknowledge the job.');
            }
        };

        try {
            if ($sameConnection) {
                $outbox->connection()->transaction($handoff);
            } else {
                $handoff();
            }
        } catch (\Throwable $error) {
            if ($sameConnection && $outbox->connection()->isRetryable($error)) {
                throw $error;
            }

            $outbox->release($message->releasedAfter(self::RETRY_SECONDS, error: $error::class));

            // Return the failure so a same-connection relay can commit the deferred record first.
            return $sameConnection
                ? $error
                : new OutboxException('Could not relay outbox job ' . $message->id . '. It remains eligible for retry.', 0, $error);
        }

        return true;
    }

    private static function missingTable(Connection $connection, QueueException $error): OutboxException
    {
        return new OutboxException(
            \sprintf('The outbox table is missing on "%s". Run php laika migrate --connection=%s.', $connection->name(), $connection->name()),
            0,
            $error,
        );
    }
}
