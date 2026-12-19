<?php

declare(strict_types=1);

namespace App\Engine\Cli\Commands;

use App\Engine\Cli\Output;
use App\Engine\Core\Application;
use App\Engine\Developer\ModuleScaffold;
use App\Engine\Module\ModuleDiscovery;
use App\Engine\Module\ModuleException;
use App\Engine\Module\ModulePath;
use App\Engine\Support\Path;

/**
 * Create modules/<Name>/module.php, the one file a module needs.
 *
 * Optional parts share their starter files with the standalone generators.
 *
 * Group paths may be nested. Discovery uses the leaf id unless a
 * module.qualified marker requests the full path joined with underscores.
 * Set modules.paths to include the immediate parent or modules/**. That is a setting somebody else owns, so the command creates
 * config/modules.php when there is none, and otherwise says what to add and
 * never edits the file.
 *
 * **It never overwrites**, and it counts a folder that differs only by case as
 * taken: on Windows and macOS `billing` and `Billing` are the same directory,
 * and on Linux they are two modules whose ids are easily confused.
 *
 * **Success is printed last.** A failed write removes what this run created, so
 * a half-made module cannot be left looking like a finished one.
 */
final class ModuleMakeCommand
{
    public const FILE = 'module.php';

    public const CONFIG = 'config/modules.php';

    /** What --with can ask for, in the order they are written. */
    public const PARTS = ['http', 'command', 'contract', 'model', 'database', 'seeder', 'templates', 'assets', 'lang'];

    public function __construct(private readonly Application $application) {}

    public function __invoke(Output $output, string $name, ?string $with = null, bool $qualified = false): int
    {
        $parts = self::parts($with);

        if ($parts === null || \in_array('seeder', $parts, true) && !\in_array('database', $parts, true)) {
            $output->error(\sprintf(
                '--with takes a comma-separated list of: %s, or all. A seeder fills the table the database part creates, so it needs database too.',
                \implode(', ', self::PARTS),
            ));

            return 1;
        }

        $segments = \explode('/', \trim(\str_replace('\\', '/', $name), '/'));

        $relative = \implode('/', $segments);
        if (!ModulePath::valid($relative)) {
            $output->error(\sprintf(
                '"%s" is not a module name. Use Billing or Plugins/Billing: each part a capital letter, then letters, digits or underscores.',
                \addcslashes($name, "\0..\37"),
            ));

            return 1;
        }

        $leaf = \array_pop($segments);
        $modules = $this->application->basePath('modules');
        $catalog = ModuleDiscovery::catalog($modules);
        $installed = \array_values($catalog);
        foreach ($catalog as $folder => $moduleId) {
            $installed = [...$installed, ...(ModuleDiscovery::identity($modules . '/' . $folder)->aliases ?? [])];
        }
        try {
            $found = ModuleDiscovery::fromConfig($this->application->config(), $this->application->basePath())->scan();
            foreach ($found as $definition) {
                $installed = [...$installed, $definition->id, ...($definition->identity->aliases ?? [])];
            }
        } catch (ModuleException) {
            // Leave invalid existing declarations to module:list.
        }
        try {
            $id = ModulePath::allocate($relative, $installed, $qualified);
        } catch (\InvalidArgumentException $error) {
            $output->error("A module called $leaf already exists. " . $error->getMessage());

            return 1;
        }

        $created = [];
        $target = $modules;

        foreach ($segments as $group) {
            $folder = $this->existing($target, $group);

            // A group folder is reused as it is, but not under other letters:
            // that is a second group on Linux and the same one on Windows.
            if ($folder !== null && $folder !== $group) {
                $output->error(\sprintf('modules/%s already exists, so modules/%s was not used. Spell it the same way.', $folder, $group));

                return 1;
            }

            $target .= DIRECTORY_SEPARATOR . $group;
            if (\is_link($target) || \is_file($target . '/module.php') || \is_link($target . '/module.php')) {
                $output->error('A group must be a local folder without module.php.');

                return 1;
            }
        }

        $taken = $this->existing($target, $leaf);

        if ($taken !== null) {
            $output->error(\sprintf('%s already exists, so %s was not created.', self::display($target, $taken), $name));

            return 1;
        }

        $root = $target . DIRECTORY_SEPARATOR . $leaf;
        $namespace = 'App\\Modules\\' . \str_replace('/', '\\', $relative);
        $files = ModuleScaffold::files($id, $namespace, $parts);
        if ($id !== $leaf) {
            $files[ModulePath::QUALIFIED] = '';
        }
        $written = [];

        foreach ([$modules, $target, $root] as $directory) {
            if (!self::ensure($directory, $created)) {
                self::undo($created, $written);
                $output->error(\sprintf('Could not create %s. Nothing was created.', $directory));

                return 1;
            }
        }

        foreach ($files as $relative => $contents) {
            $file = $root . DIRECTORY_SEPARATOR . \str_replace('/', DIRECTORY_SEPARATOR, $relative);

            if (!self::ensure(\dirname($file), $created) || @\file_put_contents($file, $contents) === false) {
                self::undo($created, $written);
                $output->error(\sprintf('Could not write %s. Nothing was created.', $file));

                return 1;
            }

            $written[] = $file;
        }

        foreach (\array_keys($files) as $relative) {
            $output->success(\sprintf('Created %s', Path::relativeTo($this->application->basePath(), $root . '/' . $relative)));
        }

        if ($id !== $leaf) {
            $output->line("Module ID: $id");
        }
        $output->line('Modules are found automatically; nothing needs registering. Check it with: php laika module:list');

        $this->registerGroup($output, $id, $target);

        return 0;
    }

    /**
     * The parts asked for, or null when one is not a part.
     *
     * @return list<string>|null
     */
    private static function parts(?string $with): ?array
    {
        if ($with === null) {
            return [];
        }

        $parts = [];

        foreach (\explode(',', $with) as $part) {
            $part = \strtolower(\trim($part));

            $part = match ($part) {
                'commands', 'contracts', 'models', 'seeders' => \substr($part, 0, -1),
                'template', 'asset' => $part . 's',
                default => $part,
            };

            if ($part === 'all') {
                $parts = [...$parts, ...self::PARTS];
            } elseif (\in_array($part, self::PARTS, true)) {
                $parts[] = $part;
            } else {
                return null;
            }
        }

        return \array_values(\array_unique($parts));
    }

    /**
     * Create $directory if it is not there, noting it so a failure can remove it.
     *
     * @param list<string> $created innermost first
     */
    private static function ensure(string $directory, array &$created): bool
    {
        if (\is_dir($directory)) {
            return true;
        }

        if (!self::ensure(\dirname($directory), $created)) {
            return false;
        }

        if (!@\mkdir($directory, 0o775) && !\is_dir($directory)) {
            return false;
        }

        \array_unshift($created, $directory);

        return true;
    }

    /**
     * Make sure the module's parent folder is a root, when that can be done safely.
     *
     * With no config/modules.php there is nothing to damage, so one is written
     * -- but only when the paths in force are the default, because a file that
     * lists only the new group would replace `modules` (config merges lists by
     * position) and a file written over paths set some other way would undo
     * them. An existing file is hand-written PHP, so it is never rewritten: the
     * line to add is printed instead.
     */
    private function registerGroup(Output $output, string $id, string $parent): void
    {
        $base = $this->application->basePath();
        $roots = ModuleDiscovery::fromConfig($this->application->config(), $base)->roots();
        if (\in_array(Path::join($base, 'modules/**'), $roots, true)) {
            return;
        }
        $wanted = \rtrim(Path::normalize($parent), '/');

        foreach ($roots as $root) {
            if (\strcasecmp(\rtrim($root, '/'), $wanted) === 0) {
                return;
            }
        }

        $relative = Path::relativeTo($base, $wanted);
        $file = $this->application->basePath(self::CONFIG);
        $default = [Path::normalize($this->application->basePath('modules'))];

        if (!\is_file($file) && $roots === $default && self::write($file, self::config($relative))) {
            $output->line(\sprintf('Added %s to modules.paths by creating %s.', $relative, self::CONFIG));

            return;
        }

        $output->warning(\sprintf(
            '%s is not in modules.paths, so %s will not load. In %s: \'paths\' => [..., \'%s\']',
            $relative,
            $id,
            self::CONFIG,
            $relative,
        ));
    }

    private static function write(string $file, string $contents): bool
    {
        $directory = \dirname($file);

        if (!\is_dir($directory) && !@\mkdir($directory, 0o775) && !\is_dir($directory)) {
            return false;
        }

        return @\file_put_contents($file, $contents) !== false;
    }

    /** $group is a validated identifier, so it is safe inside a PHP string. */
    private static function config(string $group): string
    {
        return <<<PHP
            <?php

            declare(strict_types=1);

            return [
                'paths' => ['modules', '{$group}'],
            ];

            PHP;
    }

    /** The entry in $directory that is $name, or the same name in other letters. */
    private function existing(string $directory, string $name): ?string
    {
        $entries = \is_dir($directory) ? \scandir($directory) : [];

        foreach ($entries === false ? [] : $entries as $entry) {
            if (\strcasecmp($entry, $name) === 0) {
                return $entry;
            }
        }

        return null;
    }

    private function display(string $directory, string $entry): string
    {
        return Path::relativeTo($this->application->basePath(), $directory . DIRECTORY_SEPARATOR . $entry);
    }

    /**
     * Remove what this run made: the files, then the directories innermost first.
     *
     * @param list<string> $directories
     * @param list<string> $files
     */
    private static function undo(array $directories, array $files): void
    {
        foreach ($files as $file) {
            if (\is_file($file)) {
                @\unlink($file);
            }
        }

        foreach ($directories as $directory) {
            if (\is_dir($directory)) {
                @\rmdir($directory);
            }
        }
    }
}
