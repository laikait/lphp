<?php

declare(strict_types=1);

use App\Engine\Core\Application;
use App\Engine\Database\ConnectionManager;
use App\Engine\Migration\Migrator;
use App\Engine\Module\ModuleRegistry;

/** Runs only in a newly booted CLI worker. The database write is the last step. */
final class RefactorHistory
{
    public static function run(Application $app, array $input): array
    {
        $registry = $app->container()->get(ModuleRegistry::class);
        $verify = $input['action'] === 'verifyRename';
        $id = $verify ? $input['new'] : $input['old'];
        $module = $registry->definition($id);
        if (!$module || $module->id !== $id || realpath($module->path) !== realpath(getcwd() . '/modules/' . $input['path'])) {
            throw new RuntimeException("Module $id was not discovered at the expected path. Check modules.paths.");
        }
        if ($verify && $registry->byUuid($input['uuid']) !== $module) {
            throw new RuntimeException('The new module identity did not load.');
        }
        $installed = [];
        foreach ($registry->installed() as $entry) {
            $installed[$entry === $module ? $input['new'] : $entry->id] = $registry->isEnabled($entry->id);
        }
        ksort($installed);
        $db = $app->container()->get(ConnectionManager::class);
        $state = ['installed' => $installed, 'connection' => null, 'table' => null, 'rows' => []];
        $check = static function (array $state) use ($verify, $input): array {
            if ($verify && $state !== $input['expected']) {
                throw new RuntimeException('Module activation or migration history changed since preview.');
            }
            return $state;
        };
        if (!$db->isConfigured()) {
            return $check($state);
        }
        $connection = $db->connection();
        $state['connection'] = $db->defaultName();
        $table = $app->config()->string('database.migrations.table', 'migrations') ?? 'migrations';
        $state['table'] = $table;
        if (!$connection->tables()->exists($table)) {
            return $check($state);
        }
        return $connection->transaction(static function () use ($app, $input, $connection, $table, $state, $verify, $check) {
            $seen = [];
            foreach ($connection->table($table)->orderBy('position')->get() as $row) {
                $owner = $row['module'];
                if (!in_array($owner, $input['owners'], true)) {
                    if ($owner === $input['new']) {
                        throw new RuntimeException('The target ID already owns migration history.');
                    }
                    continue;
                }
                $key = $row['migration'];
                $next = $input['new'] . substr($key, strlen($owner));
                if (!str_starts_with($key, $owner . ':') || isset($seen[$next]) || strlen($next) > 190) {
                    throw new RuntimeException("Conflicting or invalid migration $key.");
                }
                $seen[$next] = true;
                if ($next !== $key) {
                    $state['rows'][] = ['before' => $row, 'after' => $next];
                }
            }
            $migrator = $app->container()->get(Migrator::class);
            $status = static function () use ($migrator, $input): array {
                $result = [];
                foreach ($migrator->status() as $migration) {
                    [$owner, $name] = explode(':', $migration['id'], 2);
                    if (in_array($owner, [...$input['owners'], $input['new']], true)) {
                        $result[$name] = [$migration['batch'], $migration['file']];
                    }
                }
                ksort($result);
                return $result;
            };
            $state['status'] = $status();
            $check($state);
            if ($verify) {
                foreach ($state['rows'] as $change) {
                    $row = $change['before'];
                    $count = $connection->table($table)->where('migration', $row['migration'])->where('module', $row['module'])
                        ->update(['module' => $input['new'], 'migration' => $change['after']]);
                    if ($count !== 1) {
                        throw new RuntimeException('Migration changed during rename.');
                    }
                }
                if ($status() !== $state['status']) {
                    throw new RuntimeException('Migration status changed after updating the history.');
                }
            }
            return $state;
        });
    }
}
