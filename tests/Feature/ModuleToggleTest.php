<?php

declare(strict_types=1);

namespace App\Tests\Feature;

use App\Engine\Bootstrap\Bootstrap;
use App\Engine\Cli\Output;
use App\Engine\Config\ConfigCache;
use App\Engine\Core\Application;
use App\Engine\Core\ExecutionContext;
use App\Engine\Module\ModuleActivation;
use App\Engine\Module\ModuleDiscovery;
use App\Engine\Module\ModuleManager;
use App\Engine\Module\ModuleRegistry;
use App\Tests\Support\TestCase;

final class ModuleToggleTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = \sys_get_temp_dir() . '/lphp-module-toggle-' . \bin2hex(\random_bytes(8));
        \mkdir($this->base);
        $this->module('Shared');
    }

    protected function tearDown(): void
    {
        self::removeTemporaryDirectory($this->base);
        parent::tearDown();
    }

    public function test_toggles_shipped_starters_without_creating_config_files(): void
    {
        $config = ['app' => ['debug' => false], 'modules' => ['paths' => [$this->basePath('modules')]]];
        $cached = $this->app(config: $config);
        $discovery = $cached->container()->get(ModuleManager::class);
        $discovery->discover();
        self::assertTrue($discovery->registry()->writeCache(
            ModuleRegistry::cacheFile($this->base),
            ModuleDiscovery::fromConfig($cached->config(), $this->base)->roots(),
        ));
        self::assertTrue(ConfigCache::write(ConfigCache::file($this->base), $cached->config()->all(), []));

        self::assertSame([0, 'Enabled Accounts.'], $this->command('enable', 'Accounts', $config));
        self::assertSame([0, 'Enabled Workspaces.'], $this->command('enable', 'Workspaces', $config));
        self::assertSame([0, 'Enabled Accounts.'], $this->command('enable', 'Accounts', $config));
        self::assertSame(['Accounts' => true, 'Workspaces' => true], $this->switches()->read());
        self::assertFileDoesNotExist($this->base . '/config/Accounts.php');
        self::assertFileDoesNotExist($this->base . '/config/Workspaces.php');

        $modules = $this->app(config: $config)->boot()->container()->get(ModuleManager::class);
        self::assertTrue($modules->discoveredFromCache());
        $registry = $modules->registry();
        self::assertTrue($registry->isEnabled('Accounts'));
        self::assertTrue($registry->isEnabled('Workspaces'));
        self::assertSame([0, 'Disabled Accounts.'], $this->command('disable', 'Accounts', $config));
        $modules = $this->app(config: $config)->container()->get(ModuleManager::class);
        $modules->prepareAssets();
        self::assertFalse($modules->registry()->isEnabled('Accounts'));
        self::assertTrue($modules->registry()->isEnabled('Workspaces'));
    }

    public function test_an_application_copy_takes_precedence_over_the_engine_feature(): void
    {
        $this->module('Accounts');
        \mkdir($this->base . '/engine/Accounts', 0o775, true);
        \file_put_contents($this->base . '/engine/Accounts/module.php', '<?php');
        $discovery = new ModuleDiscovery($this->base, ['modules']);
        $features = new ModuleRegistry();
        foreach ($discovery->scan() as $definition) {
            $features->add($definition);
        }
        self::assertSame(
            \str_replace('\\', '/', $this->base . '/modules/Accounts'),
            \str_replace('\\', '/', (string) $features->definition('Accounts')?->path),
        );
    }

    public function test_changes_with_unsatisfied_dependencies_leave_the_previous_state(): void
    {
        $this->module('Billing', optIn: true);
        $this->module('Invoices', "\$module->requires('Billing');", optIn: true);
        [$status, $output] = $this->command('enable', 'Invoices');
        self::assertSame(1, $status);
        self::assertStringContainsString('disabled', $output);
        self::assertSame([], $this->switches()->read());

        self::assertSame(0, $this->command('enable', 'Billing')[0]);
        self::assertSame(0, $this->command('enable', 'Invoices')[0]);
        [$status, $output] = $this->command('disable', 'Billing');
        self::assertSame(1, $status);
        self::assertStringContainsString('Invoices', $output);
        self::assertSame(['Billing' => true, 'Invoices' => true], $this->switches()->read());

        self::assertSame(0, $this->command('disable', 'Invoices')[0]);
        self::assertSame(0, $this->command('disable', 'Billing')[0]);
    }

    public function test_commands_handle_config_overrides_and_can_disable_a_broken_module(): void
    {
        $this->module('Billing');
        \mkdir($this->base . '/config');
        $file = $this->base . '/config/modules.php';
        $settings = "<?php return ['disabled' => ['Billing']];\n";
        \file_put_contents($file, $settings);

        self::assertSame(1, $this->command('enable', 'Missing')[0]);
        self::assertSame(1, $this->command('disable', 'Shared')[0]);
        self::assertSame(0, $this->command('enable', 'Billing')[0]);
        self::assertSame($settings, \file_get_contents($file));
        self::assertTrue($this->app()->boot()->container()->get(ModuleManager::class)->registry()->isEnabled('Billing'));

        \file_put_contents($this->base . '/modules/Billing/module.php', "<?php return 'invalid';\n");
        self::assertSame(0, $this->command('disable', 'Billing')[0]);
        self::assertFalse($this->app()->boot()->container()->get(ModuleManager::class)->registry()->isEnabled('Billing'));
    }

    private function module(string $id, string $declarations = '', bool $optIn = false): void
    {
        $path = $this->base . '/modules/' . $id;
        \mkdir($path, 0o755, true);
        \file_put_contents($path . '/module.php', "<?php return static function (\App\Engine\Module\ModuleContext \$module): void { $declarations };");
        if ($optIn) {
            \file_put_contents($path . '/module.opt-in', '');
        }
    }

    /**
     * @param array<string, mixed> $config
     * @return array{int, string}
     */
    private function command(string $action, string $id, array $config = []): array
    {
        $app = $this->app(['laika', 'module:' . $action, $id], $config);
        $stream = \fopen('php://memory', 'r+');
        self::assertIsResource($stream);
        $app->container()->instance(Output::class, new Output($stream, $stream));
        try {
            $status = $app->run();
            \rewind($stream);

            return [$status, \trim((string) \stream_get_contents($stream))];
        } finally {
            \fclose($stream);
        }
    }

    /**
     * @param list<string> $argv
     * @param array<string, mixed> $config
     */
    private function app(array $argv = [], array $config = []): Application
    {
        $config['app']['handle_errors'] = false;

        return Bootstrap::create($this->base, ExecutionContext::cli($argv), $config);
    }

    private function switches(): ModuleActivation
    {
        return new ModuleActivation($this->base);
    }
}
