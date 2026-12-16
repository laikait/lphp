<?php

declare(strict_types=1);

namespace App\Engine\Module;

use App\Engine\Config\Config;
use App\Engine\Support\Path;

/**
 * The Discover stage: a filesystem walk, and nothing else.
 *
 * No module code runs here. The configured roots are scanned for module.php
 * files -- every directory directly under a root that has one is a module,
 * named after its directory or qualified path -- and each definition records what a later stage would otherwise have to
 * ask the filesystem again -- whether the module has an assets/ directory and
 * whether it has a Templates/ one. That is what lets a boot from the discovery
 * cache touch no module directory at all: the cache holds these answers, and
 * nothing after this stage asks the questions.
 *
 * It is its own class rather than a few methods on the manager for two reasons.
 * One is that building the cache must scan afresh -- a process that booted from
 * an old cache and wrote its registry back would make the old cache permanent --
 * and that needs discovery without a manager that may already have run. The
 * other is that "only discovery probes module directories" is a rule worth being
 * able to check, and a rule about one file is checkable.
 */
final class ModuleDiscovery
{
    public const CORE = ['Accounts', 'Collaboration', 'Icons', 'Notifications', 'Transfers', 'Workspaces'];

    /**
     * @param list<string> $roots directories of modules, or a module directory itself; relative
     *                            to the base path or absolute
     */
    public function __construct(
        private readonly string $basePath,
        private readonly array $roots,
    ) {}

    public static function fromConfig(Config $config, string $basePath): self
    {
        /** @var mixed $paths */
        $paths = $config->get('modules.paths', []);
        $roots = [];

        if (\is_string($paths)) {
            $paths = [$paths];
        }

        if (\is_array($paths)) {
            foreach ($paths as $path) {
                if (\is_string($path) && $path !== '') {
                    $roots[] = $path;
                }
            }
        }

        return new self($basePath, $roots);
    }

    /**
     * The roots this discovery walks, as absolute paths, in configured order.
     *
     * The discovery cache stores these and is ignored when they differ, which
     * covers the two ways a cache goes wrong without anybody editing a module:
     * modules.paths changed, or the application now lives in another directory.
     * The second is not exotic -- a test suite pointing at fixture modules, in a
     * checkout where somebody once ran cache:warm, is exactly that.
     *
     * @return list<string>
     */
    public function roots(): array
    {
        return \array_map(
            fn(string $relative): string => Path::normalize(
                Path::isAbsolute($relative) ? $relative : Path::join($this->basePath, $relative),
            ),
            $this->roots,
        );
    }

    /**
     * Every module under the configured roots, in no particular order.
     *
     * A root is normally a directory of modules -- modules/ -- and every
     * directory directly inside it that has a module.php is one. A root that
     * has a module.php of its own is a single module instead, which is how a
     * module kept outside modules/ is added without moving it.
     *
     * Order is the registry's job, and deliberately not filesystem order; see
     * ModuleRegistry.
     *
     * @return list<ModuleDefinition>
     *
     * @throws ModuleException when a module's directory name cannot be a module name
     */
    public function scan(): array
    {
        $found = [];
        $fallbacks = [];
        $roots = $this->roots();
        $tree = Path::join($this->basePath, 'modules');
        $recursive = \in_array($tree . '/**', $roots, true);
        foreach ($roots as $root) {
            if ($recursive && $root === $tree . '/**') {
                foreach (self::CORE as $id) {
                    $fallbacks[$id] ??= Path::join($this->basePath, 'engine', $id);
                }
                foreach (self::catalog($tree) as $relative => $id) {
                    $found[] = $this->module(Path::join($tree, $relative), \basename($relative), $id);
                }

                continue;
            }
            if ($recursive && ($root === $tree || \str_starts_with($root, $tree . '/'))) {
                continue;
            }

            // The default module tree includes its engine features. Projects
            // with a selective list can keep using modules/<id> as a root.
            $directory = \basename($root);
            if (\is_file(Path::join($root, 'module.php'))) {
                $found[] = $this->module($root, $directory);

                continue;
            }

            if ($directory === 'modules') {
                foreach (self::CORE as $id) {
                    $fallbacks[$id] ??= Path::join(\dirname($root), 'engine', $id);
                }
            } elseif (\basename(\dirname($root)) === 'modules' && \in_array($directory, self::CORE, true)) {
                $fallbacks[$directory] = Path::join(\dirname($root, 2), 'engine', $directory);
            }

            foreach ($this->entries($root) as $entry) {
                $path = Path::join($root, $entry);

                if (\is_dir($path) && \is_file(Path::join($path, 'module.php'))) {
                    $found[] = $this->module($path, $entry);
                }
            }
        }

        // A seeded application copy may contain local edits. Keep it active
        // until the application explicitly retires it during the upgrade.
        foreach ($found as $definition) {
            unset($fallbacks[$definition->id]);
        }
        foreach ($fallbacks as $id => $path) {
            if (\is_file(Path::join($path, 'module.php'))) {
                $found[] = $this->module($path, $id);
            }
        }

        return $found;
    }

    /**
     * Walk a local module tree for development tools and opt-in recursive discovery.
     *
     * @return array<string,string> local path => runtime ID
     */
    public static function catalog(string $root, string $prefix = ''): array
    {
        $result = [];
        if (\is_link($root) || !\is_dir($root)) {
            return [];
        }
        foreach (\scandir($root) ?: [] as $name) {
            $folder = $root . '/' . $name;
            if (!\preg_match(ModuleDefinition::NAME_PATTERN, $name) || \is_link($folder) || !\is_dir($folder)) {
                continue;
            }
            $path = $prefix . $name;
            $entry = $folder . '/module.php';
            if (\is_link($entry)) {
                continue;
            }
            if (\is_file($entry)) {
                $result[$path] = self::identity($folder)->id ?? ModulePath::id($path, \is_file($folder . '/' . ModulePath::QUALIFIED));
            } else {
                $result += self::catalog($folder, $path . '/');
            }
        }

        return $result;
    }

    /** @return list<string> */
    private function entries(string $root): array
    {
        if (!\is_dir($root)) {
            return [];
        }

        $entries = \scandir($root);

        if ($entries === false) {
            return [];
        }

        return \array_values(\array_filter(
            $entries,
            static fn(string $entry): bool => $entry !== '.' && $entry !== '..',
        ));
    }

    public static function identity(string $folder): ?ModuleIdentity
    {
        $file = Path::join($folder, ModuleIdentity::FILE);
        if (\is_link($file)) {
            throw new ModuleException("Linked module identity: $file");
        }
        if (!\is_file($file)) {
            return null;
        }
        if (\basename($folder) === ModuleDefinition::SHARED || \filesize($file) > 65536) {
            throw new ModuleException("Unexpected module identity: $file");
        }

        return ModuleIdentity::from(\json_decode((string) \file_get_contents($file), true));
    }

    private function module(string $path, string $directory, ?string $id = null): ModuleDefinition
    {
        if (\preg_match(ModuleDefinition::NAME_PATTERN, $directory) !== 1) {
            throw ModuleException::invalidModuleName($directory, $path);
        }

        if ($id === null && \is_file(Path::join($path, ModulePath::QUALIFIED))) {
            $local = Path::relativeTo(Path::join($this->basePath, 'modules'), $path);
            if (!ModulePath::valid($local)) {
                throw ModuleException::invalidModuleName($local, $path);
            }
            $id = ModulePath::id($local, true);
        }

        return ModuleDefinition::create(
            $path,
            $directory,
            id: $id,
            identity: self::identity($path),
            hasAssets: \is_dir(Path::join($path, ModuleDefinition::ASSETS)),
            hasTemplates: \is_dir(Path::join($path, ModuleDefinition::TEMPLATES)),
            hasLang: \is_dir(Path::join($path, ModuleDefinition::LANG)),
            optIn: \is_file(Path::join($path, ModuleDefinition::OPT_IN)),
        );
    }
}
