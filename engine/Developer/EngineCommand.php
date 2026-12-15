<?php

declare(strict_types=1);

namespace App\Engine\Developer;

use App\Engine\Cli\Input;
use App\Engine\Cli\Output;
use App\Engine\Database\ConnectionManager;
use App\Engine\Migration\MigrationFile;
use App\Engine\Migration\Migrator;
use App\Engine\Module\ModuleManager;

final class EngineCommand
{
    public function __construct(private ModuleManager $modules, private ConnectionManager $connections, private Migrator $migrations) {}

    public function __invoke(Input $input, Output $output): int
    {
        if ($input->command->name === 'engine:check') {
            return $this->check($output);
        }

        $registry = $this->modules->inventory();
        $name = $input->argument('name');
        $rows = [];
        foreach ($registry->installed() as $feature) {
            if (!$feature->isEngineFeature() || ($name !== null && $feature->id !== $name)) {
                continue;
            }
            $files = MigrationFile::in($feature);
            $rows[] = [$feature->id, $registry->isEnabled($feature->id) ? 'enabled' : 'disabled', (string) \count($files)];
        }
        if (!$rows && $name !== null) {
            $output->error('Unknown engine feature.');

            return 1;
        }
        $output->table(['Feature', 'State', 'Migrations'], $rows);

        return 0;
    }

    private function check(Output $output): int
    {
        $errors = $this->modules->validateConfiguration();
        foreach ($errors as $error) {
            $output->error($error->path . ' ' . $error->message);
        }

        $failed = !$errors->isValid();
        try {
            $files = $this->migrations->files();
            if (!$this->connections->isConfigured() && $files !== []) {
                $output->error('No database connection configured. Required by ' . \implode(', ', \array_map(static fn(MigrationFile $file): string => $file->id(), $files)) . '.');

                return 1;
            }

            $names = [];
            foreach ($files as $file) {
                $names[$file->connection ?? $this->connections->defaultName()] = true;
            }
            foreach (\array_keys($names) as $connection) {
                foreach ($this->migrations->status($connection) as $row) {
                    if ($row['batch'] === null) {
                        $output->error('Pending on ' . $connection . ' ' . $row['id']);
                        $failed = true;
                    }
                }
            }
        } catch (\Throwable $e) {
            $output->error('Check database configuration and migrations. ' . $e->getMessage());

            return 1;
        }

        if (!$failed) {
            $output->success('Configuration and migrations ready.');
        }

        return $failed ? 1 : 0;
    }
}
