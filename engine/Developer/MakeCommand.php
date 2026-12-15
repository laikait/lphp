<?php

declare(strict_types=1);

namespace App\Engine\Developer;

use App\Engine\Cli\Input;
use App\Engine\Cli\Output;
use App\Engine\Core\Application;
use App\Engine\Migration\MigrationFile;
use App\Engine\Module\ModuleDiscovery;
use App\Engine\Module\ModuleRegistry;
use App\Engine\Support\Path;

final class MakeCommand
{
    public function __construct(private readonly Application $app) {}

    public function __invoke(Input $input, Output $output, ?string $module = null): int
    {
        // A module just created by module:make may be newer than the deployment cache.
        $registry = new ModuleRegistry();
        foreach (ModuleDiscovery::fromConfig($this->app->config(), $this->app->basePath())->scan() as $definition) {
            $registry->add($definition);
        }
        $owner = $registry->definition($module ?? 'Shared');
        if (!$owner || $owner->isEngineFeature() || \is_link($owner->path)) {
            $output->error('Choose a local application module with --module.');

            return 1;
        }

        $part = \substr($input->command->name, \strlen('make:'));
        if ($part === 'migration') {
            $table = $input->option('table');
            if (!\is_string($table) || !\preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $table)) {
                $output->error('Provide --table=product using a lowercase table name of up to 63 characters.');

                return 1;
            }
            $relative = MigrationFile::DIRECTORY . '/' . \gmdate('Y_m_d_His') . '_create_' . $table . '.php';
            $body = \sprintf(self::MIGRATION, $table);
        } else {
            $name = $input->option('name') ?? $input->argument('item');
            if (!\is_string($name) || !self::valid($part, $name) || ($input->given('name') && $input->argument('item') !== null)) {
                $output->error('Give one valid name. See php laika help ' . $input->command->name . '.');

                return 1;
            }
            $folder = Path::relativeTo($this->app->basePath('modules'), $owner->path);
            if (!\preg_match('~^[A-Za-z_][A-Za-z0-9_]*(?:/[A-Za-z_][A-Za-z0-9_]*)*$~D', $folder)) {
                $output->error('The module must be under modules/ with a valid PHP namespace.');

                return 1;
            }
            $namespace = 'App\\Modules\\' . \str_replace('/', '\\', $folder);
            [$relative, $body] = ModuleScaffold::starter($part, $name, $owner->id, $namespace);
        }

        $path = $owner->file($relative);
        $directory = $owner->path;
        foreach (\explode('/', \dirname($relative)) as $segment) {
            $directory .= '/' . $segment;
            if (\is_link($directory) || (!\is_dir($directory) && !@\mkdir($directory, 0o775) && !\is_dir($directory))) {
                $output->error('Cannot create files under ' . $directory);

                return 1;
            }
        }
        $handle = @\fopen($path, 'xb');
        if (!$handle) {
            $output->error('Cannot create ' . $path . ' without overwriting.');

            return 1;
        }
        try {
            if (\fwrite($handle, $body) !== \strlen($body)) {
                \unlink($path);
                throw new \RuntimeException('Incomplete file write.');
            }
        } finally {
            \fclose($handle);
        }
        $output->success($path);
        if ($part === 'http' || $part === 'command') {
            $output->line('Register the new ' . ($part === 'http' ? 'route' : 'command') . ' in ' . $owner->entryFile . '.');
        }

        return 0;
    }

    private static function valid(string $part, string $name): bool
    {
        if ($part === 'seeder') {
            return \preg_match('/^[a-z0-9_]{1,100}$/D', $name) === 1;
        }
        if ($part === 'template' || $part === 'asset' || $part === 'lang') {
            return \preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,99}$/D', $name) === 1;
        }
        if (!\preg_match('/^[A-Z][A-Za-z0-9_]{0,99}$/D', $name)) {
            return false;
        }
        $lower = \strtolower($name);
        if (\in_array($lower, ['self', 'parent', 'static', 'bool', 'int', 'float', 'string', 'true', 'false', 'null', 'void', 'iterable', 'object', 'mixed', 'never'], true)) {
            return false;
        }

        // A PHP keyword such as Class or Match has its own token.
        $tokens = \token_get_all('<?php ' . $name);

        return ($tokens[1][0] ?? null) === \T_STRING;
    }

    private const MIGRATION = <<<'PHP'
<?php

declare(strict_types=1);

use App\Engine\Database\Structure\Table;
use App\Engine\Database\Structure\Tables;
use App\Engine\Migration\Reversible;

return new class implements Reversible {
    public function up(Tables $tables): void
    {
        $tables->create('%1$s', static function (Table $table): void {
            $table->id();
        });
    }

    public function down(Tables $tables): void
    {
        $tables->drop('%1$s');
    }
};

PHP;
}
