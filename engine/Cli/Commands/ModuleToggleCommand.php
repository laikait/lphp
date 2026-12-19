<?php

declare(strict_types=1);

namespace App\Engine\Cli\Commands;

use App\Engine\Cli\Input;
use App\Engine\Cli\Output;
use App\Engine\Config\Config;
use App\Engine\Module\ModuleActivation;
use App\Engine\Module\ModuleDefinition;
use App\Engine\Module\ModuleException;
use App\Engine\Module\ModuleManager;

final class ModuleToggleCommand
{
    public function __construct(
        private readonly ModuleManager $modules,
        private readonly ModuleActivation $activation,
        private readonly Config $config,
    ) {}

    public function __invoke(Input $input, Output $output, string $name): int
    {
        if (!$this->config->bool('modules.runtime', true)) {
            $output->error('Module activation commands require modules.runtime to be enabled.');

            return 1;
        }

        $this->modules->discover();
        $definition = $this->modules->registry()->definition($name);
        if ($definition === null) {
            $output->error(\sprintf('Module "%s" is not installed. Use php laika module:list to see the installed modules.', \addcslashes($name, "\0..\37")));

            return 1;
        }

        if (\str_starts_with($input->command->name, 'engine:') && !$definition->isEngineFeature()) {
            $output->error('Expected an engine feature.');
            return 1;
        }
        $enable = \str_ends_with($input->command->name, ':enable');
        if ($definition->id === ModuleDefinition::SHARED) {
            if ($enable) {
                $output->line('Shared is always enabled.');

                return 0;
            }

            $output->error(ModuleException::sharedCannotBeDisabled()->getMessage());

            return 1;
        }

        try {
            $this->activation->set($definition->id, $enable, $this->modules->validateActivation(...));
        } catch (ModuleException $failure) {
            $output->error($failure->getMessage());

            return 1;
        }

        $output->success(\sprintf('%s %s.', $enable ? 'Enabled' : 'Disabled', $definition->id));

        return 0;
    }
}
