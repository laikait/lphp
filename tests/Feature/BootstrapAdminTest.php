<?php

declare(strict_types=1);

namespace App\Tests\Feature;

use App\Engine\Bootstrap\Bootstrap;
use App\Engine\Cli\Output;
use App\Engine\Core\Application;
use App\Engine\Core\ExecutionContext;
use App\Engine\Database\ConnectionManager;
use App\Engine\Http\Request;
use App\Engine\Security\Csrf;
use App\Engine\Security\Signer;
use App\Modules\Accounts\Accounts;
use App\Tests\Support\TestCase;

final class BootstrapAdminTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = \sys_get_temp_dir() . '/lphp-bootstrap-admin-' . \bin2hex(\random_bytes(8));
        \mkdir($this->base . '/config', recursive: true);
    }

    protected function tearDown(): void
    {
        self::removeTemporaryDirectory($this->base);
        parent::tearDown();
    }

    public function test_bootstrap_reads_the_public_url_from_the_environment(): void
    {
        $previous = $_ENV['APP_URL'] ?? null;
        $_ENV['APP_URL'] = 'https://environment.example/shop';

        try {
            $app = $this->app();
            [$status, $link] = $this->runBootstrap($app);

            self::assertSame(0, $status);
            self::assertStringStartsWith('https://environment.example/shop/accounts/accept?token=', $link);
        } finally {
            if ($previous === null) {
                unset($_ENV['APP_URL']);
            } else {
                $_ENV['APP_URL'] = $previous;
            }
        }
    }

    public function test_php_config_supplies_the_url_without_querying_the_database_fallback(): void
    {
        \file_put_contents($this->base . '/config/app.php', <<<'PHP'
            <?php
            return [
                'url' => 'https://configured.example/shop/',
                'url_database' => ['table' => 'missing_settings'],
            ];
            PHP);

        [$status, $link] = $this->runBootstrap($this->app());

        self::assertSame(0, $status);
        self::assertStringStartsWith('https://configured.example/shop/accounts/accept?token=', $link);
    }

    public function test_bootstrap_reads_a_url_from_an_application_settings_table(): void
    {
        $app = $this->app([
            'url' => null,
            'url_database' => [
                'table' => 'site_settings',
                'key_column' => 'setting',
                'key' => 'public_address',
                'value_column' => 'content',
            ],
        ]);
        $db = $app->container()->get(ConnectionManager::class)->connection();
        $db->execute('CREATE TABLE site_settings (setting VARCHAR(40) PRIMARY KEY, content VARCHAR(255))');
        $db->table('site_settings')->insert(['setting' => 'public_address', 'content' => 'https://database.example/shop']);

        [$status, $link] = $this->runBootstrap($app);

        self::assertSame(0, $status);
        self::assertStringStartsWith('https://database.example/shop/accounts/accept?token=', $link);
    }

    public function test_cli_url_alone_is_enough_to_open_and_submit_the_invitation_form(): void
    {
        $app = $this->app(['url' => null], ['--url=http://localhost/lphp']);
        [$status, $link] = $this->runBootstrap($app);

        self::assertSame(0, $status);
        self::assertStringStartsWith('http://localhost/lphp/accounts/accept?token=', $link);
        $uri = \substr($link, \strlen('http://localhost'));
        $server = ['SCRIPT_NAME' => '/lphp/index.php', 'HTTP_HOST' => 'localhost'];
        $page = $app->handle(Request::create('GET', $uri, ['server' => $server]));

        self::assertSame(200, $page->status());
        self::assertStringContainsString('action="/lphp/accounts/accept"', $page->body());
        $cookies = [];
        foreach ($page->cookies() as $cookie) {
            $cookies[$cookie->name] = $cookie->value;
        }
        $csrf = $cookies[Csrf::COOKIE] ?? '';
        self::assertNotSame('', $csrf);
        $token = \substr($uri, \strlen('/lphp/accounts/accept?token='));
        $accepted = $app->handle(Request::create('POST', '/lphp/accounts/accept', [
            'server' => $server,
            'cookies' => $cookies,
            'body' => ['token' => $token, 'first_name' => 'Ada', 'password' => 'fixture-password', Csrf::FIELD => $csrf],
        ]));

        self::assertSame(201, $accepted->status());
    }

    public function test_missing_url_explains_the_setup_options_without_creating_an_invitation(): void
    {
        $app = $this->app(['url' => null]);
        [$status, $output] = $this->runBootstrap($app);

        self::assertSame(1, $status);
        self::assertSame('Set APP_URL or app.url, or pass --url=https://example.com.', $output);
        $db = $app->container()->get(ConnectionManager::class)->connection();
        self::assertFalse($db->table(Accounts::INVITES)->exists());
    }

    /**
     * @param array<string, mixed> $settings
     * @param list<string> $options
     */
    private function app(array $settings = [], array $options = []): Application
    {
        $context = ExecutionContext::cli(['laika', 'accounts:bootstrap', 'admin@example.test', ...$options]);
        $app = Bootstrap::create($this->base, $context, [
            'app' => $settings + ['handle_errors' => false],
            'modules' => ['paths' => [$this->basePath('modules')], 'runtime' => false],
            'Accounts' => ['enabled' => true],
            'security' => ['key' => Signer::generate(), 'counters' => 'memory'],
            'session' => ['store' => 'memory'],
            'database' => ['connections' => ['default' => ['dsn' => 'sqlite::memory:']]],
        ])->boot();
        $this->migrate($app);

        return $app;
    }

    /** @return array{int, string} */
    private function runBootstrap(Application $app): array
    {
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
