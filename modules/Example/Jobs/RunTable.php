<?php

declare(strict_types=1);

namespace App\Modules\Example\Jobs;

use App\Engine\Cache\Cache;
use App\Engine\Container\Container;
use App\Engine\Presentation\TableWork;
use App\Engine\Queue\Job;

/** Copy to the application module which owns the reports. */
final readonly class RunTable implements Job
{
    public function __construct(private TableWork $work) {}

    public function handle(Container $container, Cache $cache): void
    {
        $this->work->run($container, $cache);
    }
}
