<?php

declare(strict_types=1);

namespace App\Engine\Cli\Commands;

use App\Engine\Cli\Output;
use App\Engine\Module\ModuleManager;

final class ConfigValidateCommand
{
    public function __construct(private readonly ModuleManager $modules) {}

    public function __invoke(Output $output): int
    {
        $result = $this->modules->validateConfiguration();
        if ($result->isValid()) {
            $output->success('Module configuration is valid.');

            return 0;
        }

        foreach ($result as $error) {
            $output->error($error->path . ' ' . $error->message . '.');
        }

        return 1;
    }
}
