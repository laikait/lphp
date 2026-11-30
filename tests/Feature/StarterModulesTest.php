<?php

declare(strict_types=1);

namespace App\Tests\Feature;

use App\Engine\Auth\PasswordReset;
use App\Engine\Auth\TenantContext;
use App\Engine\Auth\Totp;
use App\Engine\Core\Application;
use App\Engine\Database\ConnectionManager;
use App\Engine\Http\Request;
use App\Engine\Http\Response;
use App\Engine\Http\StreamResponse;
use App\Engine\Http\UploadedFile;
use App\Engine\Outbox\Outbox;
use App\Engine\Queue\JobOutcome;
use App\Engine\Queue\Worker;
use App\Engine\Queue\WorkerOptions;
use App\Engine\Security\Csrf;
use App\Engine\Storage\Storage;
use App\Modules\Accounts\Accounts;
use App\Modules\Transfers\Transfers;
use App\Tests\Support\TestCase;

final class StarterModulesTest extends TestCase
{
    private const PASSWORD = 'fixture-long-password';

    private Application $app;

    /** @var array<string, array<string, string>> */
    private array $cookies = [];

    /** @var array<string, string> */
    private array $csrf = [];

    protected function setUp(): void
    {
        $this->app = $this->shippedApplication([
            'app' => ['url' => 'http://example.test'],
            'security' => ['key' => \base64_encode(\str_repeat('k', 32))],
            'database' => ['connections' => ['default' => ['dsn' => 'sqlite::memory:']]],
            'queue' => ['store' => 'database'],
            'storage' => ['disks' => ['transfer-test' => ['driver' => 'memory']]],
            'workflows' => ['enabled' => true],
            'Accounts' => ['enabled' => true],
            'Workspaces' => ['enabled' => true],
            'Transfers' => ['enabled' => true, 'disk' => 'transfer-test'],
        ])->boot();
        $this->migrate($this->app);
    }

    public function test_invitation_is_single_use_and_admin_routes_require_permission(): void
    {
        $admin = $this->createAccount('admin', bootstrap: true);
        $member = $this->createAccount('member');
        self::assertSame([Accounts::ADMIN], $admin['roles']);
        self::assertSame([Accounts::MEMBER], $member['roles']);
        self::assertSame(200, $this->send('admin', 'GET', '/accounts/admin')->status());
        self::assertSame(403, $this->send('member', 'GET', '/accounts/admin')->status());
        self::assertSame(404, $this->send('member', 'POST', '/accounts/register', [
            'email' => 'uninvited@example.test', 'password' => self::PASSWORD, 'name' => 'Uninvited',
        ])->status());
        self::assertSame(200, $this->send('member', 'POST', '/accounts/me/sign-out')->status());
        self::assertSame(401, $this->send('member', 'GET', '/accounts/me')->status());
    }

    public function test_workspace_reads_writes_audits_and_transfers_stay_scoped(): void
    {
        $this->createAccount('alice');
        $bob = $this->createAccount('bob');
        $a = $this->id($this->send('alice', 'POST', '/workspaces', ['name' => 'Workspace A']));
        $b = $this->id($this->send('bob', 'POST', '/workspaces', ['name' => 'Workspace B']));
        $pathA = '/workspaces/' . $a . '/records/shared-id';
        $pathB = '/workspaces/' . $b . '/records/shared-id';
        self::assertSame(201, $this->send('alice', 'PUT', $pathA, ['value' => '=alice'], ['Idempotency-Key' => 'same'])->status());
        self::assertSame(201, $this->send('bob', 'PUT', $pathB, ['value' => 'only-bob'], ['Idempotency-Key' => 'same'])->status());
        self::assertSame('true', $this->send('alice', 'PUT', $pathA, ['value' => '=alice'], ['Idempotency-Key' => 'same'])->header('Idempotency-Replayed'));
        self::assertSame(404, $this->send('bob', 'GET', $pathA)->status());
        self::assertSame(404, $this->send('bob', 'GET', $pathA . '/audit')->status());
        self::assertSame('only-bob', $this->data($this->send('bob', 'GET', $pathB))['value']);
        self::assertSame(200, $this->send('alice', 'GET', $pathA . '/audit')->status());
        self::assertNull($this->app->container()->get(TenantContext::class)->current());

        $export = $this->id($this->send('alice', 'POST', '/transfers/exports/workspace-records', ['workspace' => $a]));
        self::assertSame(404, $this->send('bob', 'GET', '/transfers/' . $export . '/download')->status());
        $this->processOne();
        self::assertSame('ready', $this->data($this->send('alice', 'GET', '/transfers/' . $export))['state']);
        self::assertInstanceOf(StreamResponse::class, $this->send('alice', 'GET', '/transfers/' . $export . '/download'));
        $storage = $this->app->container()->get(Storage::class)->disk('transfer-test');
        $files = $storage->files('workspaces/' . $a . '/transfers/' . $export);
        self::assertCount(1, $files);
        self::assertStringContainsString("shared-id,'=alice", $storage->get($files[0]));
        self::assertStringNotContainsString('only-bob', $storage->get($files[0]));

        $invite = $this->data($this->send('alice', 'POST', '/workspaces/' . $a . '/invitations', [
            'email' => 'bob@example.test', 'role' => 'workspace.editor',
        ]));
        self::assertIsString($invite['token']);
        self::assertSame($a, $this->id($this->send('bob', 'POST', '/workspaces/accept', ['token' => $invite['token']])));
        $revoked = $this->id($this->send('bob', 'POST', '/transfers/exports/workspace-records', ['workspace' => $a]));
        self::assertIsString($bob['id']);
        self::assertSame(200, $this->send('alice', 'DELETE', '/workspaces/' . $a . '/members/' . $bob['id'])->status());
        $this->processOne();
        $db = $this->app->container()->get(ConnectionManager::class)->connection();
        self::assertSame('blocked', $db->table(Transfers::TABLE)->where('id', $revoked)->first()['state'] ?? null);
        self::assertSame(404, $this->send('bob', 'GET', '/transfers/' . $revoked)->status());

        $db->table(Transfers::TABLE)->where('id', $export)->update(['expires_at' => \time() - 1]);
        self::assertSame(404, $this->send('alice', 'GET', '/transfers/' . $export . '/download')->status());
        self::assertSame(1, $this->app->container()->get(Transfers::class)->prune());
        self::assertFalse($storage->exists($files[0]));
    }

    public function test_two_factor_challenge_consumes_recovery_codes_and_password_reset_tokens(): void
    {
        $this->createAccount('person');
        $path = '/accounts/me/totp';
        $enrollment = $this->data($this->send('person', 'POST', $path . '/begin', ['current_password' => self::PASSWORD]));
        self::assertIsString($enrollment['secret']);
        $confirmation = $this->data($this->send('person', 'POST', $path . '/confirm', [
            'current_password' => self::PASSWORD, 'code' => Totp::code($enrollment['secret'], \time() - Totp::PERIOD),
        ]));
        self::assertIsArray($confirmation['recovery_codes']);
        $recovery = $confirmation['recovery_codes'][0];
        self::assertIsString($recovery);
        self::assertSame(200, $this->send('person', 'POST', '/accounts/me/sign-out')->status());
        $credentials = ['email' => 'person@example.test', 'password' => self::PASSWORD];
        self::assertSame(202, $this->send('person', 'POST', '/accounts/sign-in', $credentials)->status());
        self::assertSame(401, $this->send('person', 'GET', '/accounts/me')->status());
        self::assertSame(200, $this->send('person', 'POST', '/accounts/challenge', ['code' => $recovery])->status());
        self::assertSame(200, $this->send('person', 'POST', '/accounts/me/sign-out')->status());
        self::assertSame(202, $this->send('person', 'POST', '/accounts/sign-in', $credentials)->status());
        self::assertSame(401, $this->send('person', 'POST', '/accounts/challenge', ['code' => $recovery])->status());

        $container = $this->app->container();
        $account = $container->get(Accounts::class)->byLogin($credentials['email']);
        self::assertNotNull($account);
        $token = $container->get(PasswordReset::class)->token($account);
        $reset = ['token' => $token, 'password' => 'replacement-password'];
        self::assertSame(200, $this->send('person', 'POST', '/accounts/password/reset', $reset)->status());
        self::assertSame(404, $this->send('person', 'POST', '/accounts/password/reset', $reset)->status());
        self::assertSame(401, $this->send('person', 'POST', '/accounts/sign-in', $credentials)->status());
        $credentials['password'] = $reset['password'];
        self::assertSame(202, $this->send('person', 'POST', '/accounts/sign-in', $credentials)->status());
        self::assertSame(200, $this->send('person', 'POST', '/accounts/challenge', [
            'code' => Totp::code($enrollment['secret']),
        ])->status());
    }

    public function test_import_uses_worker_scope_and_preserves_a_rejection_report(): void
    {
        $this->createAccount('owner');
        $workspace = $this->id($this->send('owner', 'POST', '/workspaces', ['name' => 'Imports']));
        $path = \tempnam(\sys_get_temp_dir(), 'lphp-import-');
        self::assertIsString($path);
        $length = \file_put_contents($path, "id,value\nwidget,Widget\ninvalid id,broken\n");
        self::assertIsInt($length);
        try {
            $response = $this->send(
                'owner',
                'POST',
                '/transfers/imports/workspace-records',
                ['workspace' => $workspace],
                files: ['file' => new UploadedFile($path, 'data.csv', 'text/csv', $length, \UPLOAD_ERR_OK)],
            );
            self::assertSame(202, $response->status(), $response->body());
            $id = $this->id($response);
            $this->processOne();
            $progress = $this->data($this->send('owner', 'GET', '/transfers/' . $id))['progress'];
            self::assertIsArray($progress);
            self::assertSame([2, 1, 1], [$progress['processed'], $progress['accepted'], $progress['rejected']]);
            self::assertSame('Widget', $this->data($this->send('owner', 'GET', '/workspaces/' . $workspace . '/records/widget'))['value']);
            self::assertInstanceOf(StreamResponse::class, $this->send('owner', 'GET', '/transfers/' . $id . '/rejections'));
        } finally {
            \unlink($path);
        }
    }

    /** @return array<string, mixed> */
    private function createAccount(string $name, bool $bootstrap = false): array
    {
        $csrf = $this->data($this->send($name, 'GET', '/accounts/csrf'))['csrf'];
        self::assertIsString($csrf);
        $this->csrf[$name] = $csrf;
        $email = $name . '@example.test';
        $token = $this->app->container()->get(Accounts::class)->invite($email, $bootstrap);
        $body = ['name' => $name, 'token' => $token, 'password' => self::PASSWORD];
        $created = $this->send($name, 'POST', '/accounts/accept', $body);
        self::assertSame(201, $created->status(), $created->body());
        self::assertSame(404, $this->send($name, 'POST', '/accounts/accept', $body)->status());
        $signedIn = $this->send($name, 'POST', '/accounts/sign-in', ['email' => $email, 'password' => self::PASSWORD]);
        self::assertSame(200, $signedIn->status(), $signedIn->body());
        $csrf = $this->data($this->send($name, 'GET', '/accounts/csrf'))['csrf'];
        self::assertIsString($csrf);
        $this->csrf[$name] = $csrf;

        return $this->data($signedIn);
    }

    private function processOne(): void
    {
        $container = $this->app->container();
        self::assertSame(1, $container->get(Outbox::class)->relay($container->get(ConnectionManager::class)->connection()));
        self::assertSame(JobOutcome::Completed, $container->get(Worker::class)->runOnce(new WorkerOptions()));
    }

    /**
     * @param array<string, string>       $body
     * @param array<string, string>       $headers
     * @param array<string, UploadedFile> $files
     */
    private function send(string $browser, string $method, string $path, array $body = [], array $headers = [], array $files = []): Response
    {
        if (isset($this->csrf[$browser])) {
            $headers['X-CSRF-Token'] = $this->csrf[$browser];
        }
        $response = $this->app->handle(Request::create($method, $path, [
            'cookies' => $this->cookies[$browser] ?? [], 'body' => $body, 'files' => $files,
            'headers' => $headers + ['Accept' => 'application/json'],
        ]));
        foreach ($response->cookies() as $cookie) {
            $this->cookies[$browser][$cookie->name] = $cookie->value;
            if ($cookie->name === Csrf::COOKIE) {
                $this->csrf[$browser] = $cookie->value;
            }
        }

        return $response;
    }

    private function id(Response $response): string
    {
        $id = $this->data($response)['id'] ?? null;
        self::assertIsString($id, $response->body());

        return $id;
    }

    /** @return array<string, mixed> */
    private function data(Response $response): array
    {
        /** @var array<string, mixed> $data */
        $data = \json_decode($response->body(), true, flags: \JSON_THROW_ON_ERROR);

        return $data;
    }
}
