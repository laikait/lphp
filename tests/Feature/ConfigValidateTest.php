<?php

declare(strict_types=1);

namespace App\Tests\Feature;

use App\Engine\Bootstrap\Bootstrap;
use App\Engine\Cli\Output;
use App\Engine\Core\ExecutionContext;
use App\Tests\Support\TestCase;

final class ConfigValidateTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = \sys_get_temp_dir() . '/lphp-config-validation-' . \bin2hex(\random_bytes(8));
        \mkdir($this->base . '/modules/SettingsCheck', recursive: true);
        \file_put_contents($this->base . '/modules/SettingsCheck/module.php', <<<'PHP'
            <?php
            use App\Engine\Module\ModuleContext;
            use App\Engine\Schema\Field;
            use App\Engine\Schema\Schema;
            return static function (ModuleContext $module): void {
                $module->config(['page_size' => 20, 'tls' => ['enabled' => true]]);
                $module->configSchema(Schema::of(
                    'SettingsCheck',
                    Field::int('page_size')->range(1, 100),
                    Field::object('tls', Schema::of('tls', Field::bool('enabled'))),
                    Field::string('api_key')->oneOf(['expected-secret']),
                ), secrets: ['api_key']);
                $module->onBoot(static function (): void {
                    throw new \RuntimeException('Config validation ran a boot callback.');
                });
            };
            PHP);
    }

    protected function tearDown(): void
    {
        self::removeTemporaryDirectory($this->base);
        parent::tearDown();
    }

    public function test_validation_reports_strict_errors_from_all_enabled_modules_without_exposing_secrets(): void
    {
        [$status, $output] = $this->validate([
            'SettingsCheck' => ['page_size' => '20', 'tls' => ['enabled' => 'yes'], 'api_key' => 'actual-secret'],
            'Transfers' => ['enabled' => true, 'download_ttl' => 0],
            'Notifications' => ['enabled' => false, 'page_size' => -1],
        ]);

        self::assertSame(1, $status);
        self::assertStringContainsString('SettingsCheck.page_size must be an integer.', $output);
        self::assertStringContainsString('SettingsCheck.tls.enabled must be a boolean.', $output);
        self::assertStringContainsString('SettingsCheck.api_key has an invalid or missing secret value.', $output);
        self::assertStringContainsString('Transfers.download_ttl must be at least 1.', $output);
        self::assertStringNotContainsString('expected-secret', $output);
        self::assertStringNotContainsString('actual-secret', $output);
        self::assertStringNotContainsString('Notifications.', $output);
    }

    public function test_validation_accepts_defaults_without_booting_the_module(): void
    {
        self::assertSame([0, 'Module configuration is valid.'], $this->validate([
            'SettingsCheck' => ['api_key' => 'expected-secret'],
            'Transfers' => ['enabled' => true],
        ]));
        [$status, $output] = $this->validate([]);
        self::assertSame(1, $status);
        self::assertStringContainsString('SettingsCheck.api_key has an invalid or missing secret value.', $output);
    }

    /** @param array<string, mixed> $config
     *  @return array{int, string}
     */
    private function validate(array $config): array
    {
        $app = Bootstrap::create($this->base, ExecutionContext::cli(['laika', 'config:validate']), $config + [
            'app' => ['handle_errors' => false],
            'modules' => ['paths' => [$this->basePath('modules'), 'modules'], 'runtime' => false],
        ]);
        $stream = \fopen('php://memory', 'r+');
        self::assertIsResource($stream);
        $app->container()->instance(Output::class, new Output($stream));
        try {
            $status = $app->run();
            \rewind($stream);

            return [$status, \trim((string) \stream_get_contents($stream))];
        } finally {
            \fclose($stream);
        }
    }
}
