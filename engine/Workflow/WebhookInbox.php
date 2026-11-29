<?php

declare(strict_types=1);

namespace App\Engine\Workflow;

use App\Engine\Database\Connection;
use App\Engine\Http\HttpException;
use App\Engine\Http\Request;
use App\Engine\Outbox\Outbox;
use App\Engine\Queue\Job;
use App\Engine\Security\Webhook;
use App\Engine\Security\Webhooks;

final class WebhookInbox
{
    public const TABLE = 'webhook_inbox';

    public function __construct(private readonly Webhooks $webhooks, private readonly Outbox $outbox) {}

    /**
     * Return true for a new delivery and false for a verified duplicate.
     *
     * @param \Closure(Webhook): Job $job
     */
    public function accept(Connection $db, string $source, Request $request, \Closure $job, ?string $queue = null): bool
    {
        if ($db->inTransaction()) {
            throw new \InvalidArgumentException('The webhook inbox owns the transaction for accepting a delivery.');
        }

        $delivery = $this->webhooks->verify($source, $request);

        if ($delivery->deliveryKey === null || $delivery->deliveryKey === '') {
            throw HttpException::badRequest('The signed webhook has no delivery ID.');
        }

        $id = \hash('sha256', \serialize([$source, $delivery->deliveryKey]));

        return $db->transaction(function (Connection $db) use ($id, $source, $delivery, $job, $queue): bool {
            if (!UniqueClaim::insert($db, self::TABLE, ['id' => $id, 'source' => $source, 'received_at' => \time()])) {
                return false;
            }

            $jobId = $this->outbox->record($db, $job($delivery), $queue);
            $db->table(self::TABLE)->where('id', $id)->update(['job_id' => $jobId]);

            return true;
        }, retries: 2);
    }
}
