<?php

declare(strict_types=1);

namespace App\Engine\Presentation;

/** Reauthorize and rebuild the scoped table inside the worker. */
interface TableTask
{
    /** @param array<string,scalar|null> $context */
    public function table(array $context): Table;
}
