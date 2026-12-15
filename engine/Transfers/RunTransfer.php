<?php

declare(strict_types=1);

namespace App\Engine\Transfers;

use App\Engine\Queue\Job;

final class RunTransfer implements Job
{
    public function __construct(private readonly string $id) {}

    /** @param array<string, mixed> $data */
    public function __unserialize(array $data): void
    {
        // PHP includes the declaring class in a serialized private property.
        $id = $data["\0" . self::class . "\0id"] ?? $data["\0App\\Modules\\Transfers\\RunTransfer\0id"] ?? null;
        if (!\is_string($id)) {
            throw new \UnexpectedValueException('Missing transfer job ID.');
        }
        $this->id = $id;
    }

    public function handle(Transfers $transfers): void
    {
        $transfers->process($this->id);
    }
}
