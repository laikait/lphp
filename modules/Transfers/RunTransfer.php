<?php

declare(strict_types=1);

namespace App\Modules\Transfers;

use App\Engine\Queue\Job;

final class RunTransfer implements Job
{
    public function __construct(private readonly string $id) {}

    public function handle(Transfers $transfers): void
    {
        $transfers->process($this->id);
    }
}
