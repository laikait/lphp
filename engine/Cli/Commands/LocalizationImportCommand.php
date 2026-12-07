<?php

declare(strict_types=1);

namespace App\Engine\Cli\Commands;

use App\Engine\Cli\Output;
use App\Engine\Config\Config;
use App\Engine\Core\Application;
use App\Engine\Database\ConnectionManager;
use App\Engine\Localization\TranslationImporter;
use App\Engine\Module\ModuleDefinition;
use App\Engine\Module\ModuleRegistry;

final class LocalizationImportCommand
{
    public function __construct(
        private readonly Application $app,
        private readonly Config $config,
        private readonly ConnectionManager $connections,
        private readonly ModuleRegistry $modules,
    ) {}

    public function __invoke(Output $output, bool $legacy = false): int
    {
        $directories = [];

        if ($legacy) {
            $directories[''] = $this->app->basePath('lang');
            foreach ($this->modules->installed() as $module) {
                $directories[$module->id] = $module->file(ModuleDefinition::LANG);
            }
        }

        (new TranslationImporter($this->connections->connection($this->config->string('localization.connection') ?: null)))
            ->import($directories);

        $output->success('Translations imported.');

        return 0;
    }
}
