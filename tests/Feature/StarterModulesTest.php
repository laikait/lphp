<?php

declare(strict_types=1);

namespace App\Tests\Feature;

use App\Engine\Accounts\AccountRoles;
use App\Engine\Accounts\Accounts;
use App\Engine\Auth\AccessRegistry;
use App\Engine\Auth\Authorizer;
use App\Engine\Auth\Capability;
use App\Engine\Auth\PasswordReset;
use App\Engine\Auth\Role;
use App\Engine\Auth\TenantContext;
use App\Engine\Auth\Totp;
use App\Engine\Cli\CommandDispatcher;
use App\Engine\Cli\CommandRegistry;
use App\Engine\Cli\ConsoleKernel;
use App\Engine\Cli\Output;
use App\Engine\Core\Application;
use App\Engine\Core\ExecutionContext;
use App\Engine\Database\ConnectionManager;
use App\Engine\Error\ErrorHandler;
use App\Engine\Filter\FilterEngine;
use App\Engine\Hook\HookEngine;
use App\Engine\Http\Request;
use App\Engine\Http\Response;
use App\Engine\Http\StreamResponse;
use App\Engine\Http\UploadedFile;
use App\Engine\Migration\Migrator;
use App\Engine\Notifications\Notifications;
use App\Engine\Outbox\Outbox;
use App\Engine\Queue\JobOutcome;
use App\Engine\Queue\Worker;
use App\Engine\Queue\WorkerOptions;
use App\Engine\Routing\Router;
use App\Engine\Security\Csrf;
use App\Engine\Storage\Storage;
use App\Engine\Transfers\RunTransfer;
use App\Engine\Transfers\Transfers;
use App\Engine\Workflow\CsvImports;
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
            'Collaboration' => ['enabled' => true],
            'Workspaces' => ['enabled' => true],
            'Transfers' => ['enabled' => true, 'disk' => 'transfer-test'],
            'Notifications' => ['enabled' => true, 'page_size' => 1],
        ])->boot();
        $this->migrate($this->app);
    }

    public function test_database_features_can_run_without_routes_and_keep_the_original_migration_ids(): void
    {
        $options = ['enabled' => true, 'routes' => false];
        $app = $this->shippedApplication([
            'Accounts' => $options,
            'Notifications' => $options,
            'Transfers' => $options,
            'Workspaces' => $options,
            'workflows' => ['enabled' => true],
            'database' => ['default' => 'main', 'connections' => [
                'main' => ['dsn' => 'sqlite::memory:'],
                'reports' => ['dsn' => 'sqlite::memory:'],
            ]],
        ])->boot();
        $container = $app->container();
        $router = $container->get(Router::class);
        foreach (['accounts.sign-in', 'social.callback', 'notifications.index', 'transfers.index', 'workspaces.index'] as $name) {
            self::assertNull($router->route($name));
        }
        $migrator = $container->get(Migrator::class);
        $migrator->migrate();
        $ids = \array_column($migrator->status(), 'id');
        foreach ([
            'Accounts:2026_11_30_000100_create_accounts',
            'Workspaces:2026_11_30_000200_create_workspaces',
            'Notifications:2026_11_30_000600_create_notifications',
            'Transfers:2026_11_30_000300_create_transfers',
        ] as $id) {
            self::assertContains($id, $ids);
            self::assertNotContains($id, \array_column($migrator->status('reports'), 'id'));
        }
        self::assertSame($container->get(\App\Engine\Workspaces\Workspaces::class), $container->get('App\\Modules\\Workspaces\\Workspaces'));
        $inbox = $container->get(Notifications::class);
        self::assertSame($inbox, $container->get('App\\Modules\\Notifications\\Notifications'));
        $id = $inbox->send('123', 'Title', 'Message');
        self::assertSame(0, $migrator->migrate());
        $db = $container->get(ConnectionManager::class)->connection();
        self::assertTrue($db->table(Notifications::TABLE)->where('id', $id)->exists());
    }

    public function test_a_transfer_job_queued_before_the_move_retains_its_private_id(): void
    {
        $legacy = "O:33:\"App\\Modules\\Transfers\\RunTransfer\":1:{s:37:\"\0App\\Modules\\Transfers\\RunTransfer\0id\";s:3:\"abc\";}";
        self::assertEquals(new RunTransfer('abc'), \unserialize($legacy));
    }

    public function test_shipped_module_routes_are_named_and_can_generate_urls(): void
    {
        $router = $this->app->container()->get(Router::class);

        self::assertCount($router->count(), $router->namedRoutes());
        self::assertSame('GET', $router->route('accounts.accept')?->method());
        self::assertSame('POST', $router->route('accounts.accept.submit')?->method());
        self::assertSame('/accounts/sign-in', $router->url('accounts.sign-in'));
        self::assertSame('/workspaces/42/members', $router->url('workspaces.members.index', ['workspace' => 42]));
        self::assertSame('/transfers/42/download', $router->url('transfers.download', ['id' => 42]));
        self::assertSame('POST', $router->route('social.callback.post')?->method());
    }

    public function test_invitation_is_single_use_and_admin_routes_require_permission(): void
    {
        $started = \time();
        $admin = $this->createAccount('admin', bootstrap: true);
        $member = $this->createAccount('member');
        $db = $this->app->container()->get(ConnectionManager::class)->connection();
        foreach ([Accounts::USERS, Accounts::ROLES, Accounts::INVITES] as $table) {
            $rows = $db->table($table)->get();
            self::assertCount(2, $rows);
            foreach ($rows as $row) {
                self::assertGreaterThanOrEqual($started, (int) $row['created_at']);
                self::assertLessThanOrEqual(\time(), (int) $row['created_at']);
            }
        }
        self::assertSame([Accounts::ADMIN], $admin['roles']);
        self::assertSame([Accounts::MEMBER], $member['roles']);
        self::assertSame(200, $this->send('admin', 'GET', '/accounts/admin')->status());
        self::assertSame(403, $this->send('member', 'GET', '/accounts/admin')->status());
        self::assertSame(404, $this->send('member', 'POST', '/accounts/register', [
            'email' => 'uninvited@example.test', 'password' => self::PASSWORD, 'first_name' => 'Uninvited',
        ])->status());
        self::assertSame(200, $this->send('member', 'POST', '/accounts/me/sign-out')->status());
        self::assertSame(401, $this->send('member', 'GET', '/accounts/me')->status());
    }

    public function test_collaboration_routes_require_login_permission_and_csrf(): void
    {
        $path = '/editor/collaboration';
        $read = $path . '?document=demo:forms:story';
        self::assertSame(401, $this->send('guest', 'GET', $read)->status());
        $this->createAccount('writer');
        self::assertSame(403, $this->send('writer', 'GET', $read)->status());
        $roles = $this->app->container()->get(AccountRoles::class);
        $roles->save('writers', '{"collaboration":{"view":true,"save":true}}');
        $roles->grant('writer@example.test', 'writers');
        self::assertSame(200, $this->send('writer', 'POST', '/accounts/sign-in', [
            'email' => 'writer@example.test', 'password' => self::PASSWORD,
        ])->status());
        self::assertSame(200, $this->send('writer', 'GET', $read)->status());
        self::assertStringContainsString('demo:forms:story', $this->send('writer', 'GET', '/forms')->body());
        $body = ['document' => 'demo:forms:story', 'version' => '0', 'action' => 'save', 'content' => '<p>Tea</p>'];
        self::assertSame(403, $this->app->handle(Request::create('POST', $path, [
            'cookies' => $this->cookies['writer'], 'body' => $body, 'headers' => ['Accept' => 'application/json'],
        ]))->status());
        self::assertSame(1, $this->data($this->send('writer', 'POST', $path, $body))['version']);
    }

    public function test_export_notifications_are_private_deduplicated_and_can_be_read(): void
    {
        $owner = $this->createAccount('owner');
        $this->createAccount('other');
        $workspace = $this->id($this->send('owner', 'POST', '/workspaces', ['name' => 'Finance']));
        $export = $this->id($this->send('owner', 'POST', '/transfers/exports/workspace-records', ['workspace' => $workspace]));

        self::assertSame(401, $this->send('guest', 'GET', '/notifications')->status());
        $container = $this->app->container();
        $hooks = $container->get(HookEngine::class);
        $failure = static function (): never {
            throw new \RuntimeException('Delivery did not finish.');
        };
        $hooks->add('transfers.export.ready', $failure, priority: 20);
        try {
            $container->get(Transfers::class)->process($export);
            self::fail('The export should roll back when notification delivery fails.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Delivery did not finish.', $exception->getMessage());
        } finally {
            $hooks->remove('transfers.export.ready', $failure);
        }
        $db = $container->get(ConnectionManager::class)->connection();
        self::assertSame('queued', $db->table(Transfers::TABLE)->where('id', $export)->first()['state'] ?? null);
        self::assertSame(0, $db->table(Notifications::TABLE)->count());

        $this->processOne();
        self::assertIsString($owner['id']);
        $hooks->do('transfers.export.ready', $owner['id'], $export);
        $response = $this->app->handle(Request::create('GET', '/notifications', [
            'cookies' => $this->cookies['owner'],
        ]));
        self::assertSame(200, $response->status());
        self::assertSame('application/json; charset=UTF-8', $response->header('Content-Type'));
        self::assertSame('private, no-store', $response->header('Cache-Control'));
        $inbox = $this->data($response);
        self::assertSame(1, $inbox['unread_count']);
        self::assertNull($inbox['next_offset']);
        self::assertIsArray($inbox['notifications']);
        self::assertCount(1, $inbox['notifications']);
        $notice = $inbox['notifications'][0];
        self::assertIsArray($notice);
        self::assertSame('/transfers/' . $export . '/download', $notice['url']);
        self::assertIsString($notice['id']);
        $path = '/notifications/' . $notice['id'];

        self::assertSame([], $this->data($this->send('other', 'GET', '/notifications'))['notifications']);
        self::assertSame(404, $this->send('other', 'GET', $path)->status());
        self::assertSame(404, $this->send('other', 'POST', $path . '/read')->status());
        self::assertSame(403, $this->app->handle(Request::create('POST', $path . '/read', [
            'cookies' => $this->cookies['owner'],
        ]))->status());

        $next = $container->get(Notifications::class)->send($owner['id'], '<em>Report</em>', '<em>Is ready</em>');
        $detail = $this->send('owner', 'GET', '/notifications/' . $next, headers: ['Accept' => 'text/html']);
        self::assertSame(200, $detail->status());
        self::assertSame('application/json; charset=UTF-8', $detail->header('Content-Type'));
        self::assertSame('<em>Report</em>', $this->data($detail)['title']);
        self::assertSame(1, $this->data($this->send('owner', 'GET', '/notifications?offset=0'))['next_offset']);
        $read = $this->send('owner', 'POST', $path . '/read', headers: ['Accept' => 'text/html']);
        self::assertSame(200, $read->status());
        self::assertSame(['read' => true], $this->data($read));
        self::assertSame(1, $this->data($this->send('owner', 'GET', '/notifications/unread-count'))['unread_count']);
        self::assertSame(['updated' => 1], $this->data($this->send('owner', 'POST', '/notifications/read-all')));
        self::assertSame(0, $this->data($this->send('owner', 'GET', '/notifications/unread-count?after=read-all'))['unread_count']);
    }

    public function test_database_role_commands_update_permissions_and_keep_other_assignments(): void
    {
        $this->createAccount('member');
        $email = 'member@example.test';
        self::assertSame(403, $this->send('member', 'GET', '/accounts/admin')->status());

        $allowed = '{"accounts":{"manage":true}}';
        self::assertSame([0, 'Saved database role "support".'], $this->defineDatabaseRole('support', $allowed));
        $db = $this->app->container()->get(ConnectionManager::class)->connection();
        self::assertSame($allowed, $db->table(AccountRoles::DEFINITIONS)->first()['access'] ?? null);
        [$status, $listing] = $this->roleCommand('list');
        self::assertSame(0, $status);
        self::assertStringContainsString('support', $listing);
        self::assertStringContainsString('accounts.manage', $listing);
        self::assertSame([0, 'Role granted.'], $this->roleCommand('grant', $email, 'support'));
        self::assertSame(401, $this->send('member', 'GET', '/accounts/me')->status());
        $signedIn = $this->send('member', 'POST', '/accounts/sign-in', ['email' => $email, 'password' => self::PASSWORD]);
        self::assertSame(200, $signedIn->status());
        self::assertEqualsCanonicalizing([Accounts::MEMBER, 'support'], $this->data($signedIn)['roles']);
        self::assertSame([0, 'This account already has the database role.'], $this->roleCommand('grant', $email, 'support'));
        self::assertSame(200, $this->send('member', 'GET', '/accounts/admin')->status());
        $container = $this->app->container();
        $identity = $container->get(Accounts::class)->byLogin($email)?->identity;
        self::assertNotNull($identity);
        self::assertFalse($container->get(Authorizer::class)->allows($identity->withRoles(['support']), 'accounts.manage'));

        self::assertSame(0, $this->defineDatabaseRole('support', '{"accounts":{"manage":false}}')[0]);
        self::assertSame(403, $this->send('member', 'GET', '/accounts/admin')->status());

        // A module might later declare the same name. Existing stored
        // assignments keep resolving against their original definition.
        $container->get(AccessRegistry::class)->declareRole(new Role('support', ['accounts.manage']));
        $withCollision = $container->get(Accounts::class)->byLogin($email)?->identity;
        self::assertNotNull($withCollision);
        self::assertSame([], $container->get(Authorizer::class)->grantsFor($withCollision));
        $db->table(AccountRoles::DEFINITIONS)->where('role', 'support')->delete();
        $withoutDefinition = $container->get(Accounts::class)->byLogin($email)?->identity;
        self::assertNotNull($withoutDefinition);
        self::assertSame(['support' => []], $withoutDefinition->storedRoles);

        self::assertSame([0, 'Role revoked.'], $this->roleCommand('revoke', $email, 'support'));
        self::assertSame(401, $this->send('member', 'GET', '/accounts/me')->status());
        $signedIn = $this->send('member', 'POST', '/accounts/sign-in', ['email' => $email, 'password' => self::PASSWORD]);
        self::assertSame([Accounts::MEMBER], $this->data($signedIn)['roles']);
    }

    public function test_database_roles_refuse_invalid_access_or_a_code_role_name(): void
    {
        self::assertSame([1, 'The role "accounts.admin" is defined in a module.'], $this->defineDatabaseRole(Accounts::ADMIN, '{}'));
        self::assertSame([1, 'No module declares the capability "accounts.missing".'], $this->defineDatabaseRole('support', '{"accounts":{"missing":true}}'));
        self::assertSame(1, $this->defineDatabaseRole('support', '{"accounts":{"manage":1}}')[0]);
        self::assertSame(1, $this->defineDatabaseRole('support', '{"accounts":{"*":true}}')[0]);
        self::assertSame(1, $this->defineDatabaseRole('support', '[]')[0]);
        self::assertSame([0, 'No database roles are defined.'], $this->roleCommand('list'));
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

    public function test_accounts_store_name_parts_and_preserve_the_display_name(): void
    {
        $profile = $this->createAccount('admin', bootstrap: true, names: [
            'first_name' => '  Ada ', 'middle_name' => 'Byron', 'last_name' => 'Lovelace',
        ]);
        self::assertSame('Ada Byron Lovelace', $profile['name']);
        self::assertSame('Ada', $profile['first_name']);
        self::assertSame('Byron', $profile['middle_name']);
        self::assertSame('Lovelace', $profile['last_name']);

        $profile = $this->data($this->send('admin', 'PATCH', '/accounts/me', ['middle_name' => '']));
        self::assertSame('Ada Lovelace', $profile['name']);
        self::assertNull($profile['middle_name']);
        self::assertSame('Lovelace', $profile['last_name']);
        self::assertSame(400, $this->send('admin', 'PATCH', '/accounts/me', ['first_name' => '   '])->status());

        $list = $this->data($this->send('admin', 'GET', '/accounts/admin'))['accounts'];
        self::assertIsArray($list);
        self::assertSame('Ada Lovelace', $list[0]['name']);
        self::assertSame('Lovelace', $list[0]['last_name']);

        $legacy = $this->data($this->send('admin', 'PATCH', '/accounts/me', ['name' => 'Ada King']));
        self::assertSame('Ada King', $legacy['name']);
        self::assertSame('Ada King', $legacy['first_name']);
        self::assertNull($legacy['last_name']);
    }

    public function test_password_pages_load_visibility_controls(): void
    {
        foreach (['/accounts/accept', '/accounts/password/reset'] as $path) {
            $page = $this->app->handle(Request::create('GET', $path, ['query' => ['token' => 'sample']]));
            self::assertSame(200, $page->status());
            self::assertStringContainsString('type="password" autocomplete="new-password"', $page->body());
            self::assertStringContainsString('data-laika-form="account"', $page->body());
            self::assertStringContainsString('css/laika-ui.css', $page->body());
            self::assertStringContainsString('js/laika-ui.js', $page->body());
        }
    }

    public function test_two_factor_challenge_consumes_recovery_codes_and_password_reset_tokens(): void
    {
        $this->createAccount('person');
        $path = '/accounts/me/totp';
        $enrollment = $this->data($this->send('person', 'POST', $path . '/begin', ['current_password' => self::PASSWORD]));
        self::assertIsString($enrollment['secret']);
        // Confirm with this step's code and sign in with the next one's: each is
        // still in the window if a step ends before the request is checked.
        $confirmation = $this->data($this->send('person', 'POST', $path . '/confirm', [
            'current_password' => self::PASSWORD, 'code' => Totp::code($enrollment['secret']),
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
        $code = Totp::code($enrollment['secret'], \time() + Totp::PERIOD);
        self::assertSame(401, $this->send('person', 'POST', '/accounts/challenge', ['code' => $code])->status());
        self::assertSame(404, $this->send('person', 'POST', '/accounts/password/reset', $reset)->status());
        self::assertSame(401, $this->send('person', 'POST', '/accounts/sign-in', $credentials)->status());
        $credentials['password'] = $reset['password'];
        self::assertSame(202, $this->send('person', 'POST', '/accounts/sign-in', $credentials)->status());
        self::assertSame(200, $this->send('person', 'POST', '/accounts/challenge', [
            'code' => $code,
        ])->status());
    }

    public function test_password_reset_revokes_sessions_in_other_browsers(): void
    {
        $this->createAccount('person');
        $this->send('other', 'GET', '/accounts/csrf');
        $credentials = ['email' => 'person@example.test', 'password' => self::PASSWORD];
        self::assertSame(200, $this->send('other', 'POST', '/accounts/sign-in', $credentials)->status());
        self::assertSame(200, $this->send('other', 'GET', '/accounts/me')->status());
        $container = $this->app->container();
        $account = $container->get(Accounts::class)->byLogin($credentials['email']);
        self::assertNotNull($account);
        $token = $container->get(PasswordReset::class)->token($account);

        self::assertSame(200, $this->send('person', 'POST', '/accounts/password/reset', ['token' => $token, 'password' => 'replacement-password'])->status());
        self::assertSame(401, $this->send('person', 'GET', '/accounts/me')->status());
        self::assertSame(401, $this->send('other', 'GET', '/accounts/me')->status());
        $credentials['password'] = 'replacement-password';
        self::assertSame(200, $this->send('other', 'POST', '/accounts/sign-in', $credentials)->status());
    }

    public function test_administrators_can_contain_accounts_and_keep_one_active_administrator(): void
    {
        $admin = $this->createAccount('admin', bootstrap: true);
        $member = $this->createAccount('member');
        self::assertIsString($admin['id']);
        self::assertIsString($member['id']);
        $primary = '/accounts/admin/' . $admin['id'];
        $target = '/accounts/admin/' . $member['id'];
        $reauthenticate = ['current_password' => self::PASSWORD];
        $login = ['email' => 'member@example.test', 'password' => self::PASSWORD];

        self::assertSame(409, $this->send('admin', 'POST', $primary . '/demote', $reauthenticate)->status());
        self::assertSame(409, $this->send('admin', 'POST', $primary . '/suspend', $reauthenticate)->status());
        self::assertSame(403, $this->send('member', 'POST', $primary . '/suspend', $reauthenticate)->status());
        self::assertSame(200, $this->send('admin', 'POST', $target . '/promote', $reauthenticate)->status());
        self::assertSame(401, $this->send('member', 'GET', '/accounts/me')->status());
        self::assertSame(200, $this->send('member', 'POST', '/accounts/sign-in', $login)->status());
        self::assertSame(200, $this->send('member', 'GET', '/accounts/admin')->status());
        self::assertSame(200, $this->send('admin', 'POST', $target . '/demote', $reauthenticate)->status());
        self::assertSame(401, $this->send('member', 'GET', '/accounts/admin')->status());

        self::assertSame(200, $this->send('member', 'POST', '/accounts/sign-in', $login)->status());
        $provider = $this->app->container()->get(Accounts::class);
        $reset = $this->app->container()->get(PasswordReset::class);
        $account = $provider->byLogin($login['email']);
        self::assertNotNull($account);
        $token = $reset->token($account);
        self::assertSame(200, $this->send('admin', 'POST', $target . '/suspend', $reauthenticate)->status());
        self::assertSame(401, $this->send('member', 'GET', '/accounts/me')->status());
        self::assertSame(401, $this->send('member', 'POST', '/accounts/sign-in', $login)->status());
        self::assertSame(200, $this->send('admin', 'POST', $target . '/reactivate', $reauthenticate)->status());
        self::assertNull($reset->check($token));
        self::assertSame(401, $this->send('member', 'GET', '/accounts/me')->status());
        self::assertSame(200, $this->send('member', 'POST', '/accounts/sign-in', $login)->status());
        self::assertSame(403, $this->send('member', 'GET', '/accounts/admin')->status());
    }

    public function test_workspace_read_policy_applies_at_export_creation_processing_and_download(): void
    {
        $this->createAccount('owner');
        $workspace = $this->id($this->send('owner', 'POST', '/workspaces', ['name' => 'Exports']));
        $path = '/transfers/exports/workspace-records';
        $fields = ['workspace' => $workspace];
        $ready = $this->id($this->send('owner', 'POST', $path, $fields));
        $this->processOne();
        $pending = $this->id($this->send('owner', 'POST', $path, $fields));

        $this->app->container()->get(FilterEngine::class)->add(
            Authorizer::DECISION_FILTER,
            static fn(bool $allowed, Capability $capability): bool => $allowed && $capability->name !== 'workspace.read',
        );

        self::assertSame(403, $this->send('owner', 'POST', $path, $fields)->status());
        self::assertSame(403, $this->send('owner', 'GET', '/transfers/' . $ready . '/download')->status());
        $this->processOne();
        self::assertSame('blocked', $this->data($this->send('owner', 'GET', '/transfers/' . $pending))['state']);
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
            $db = $this->app->container()->get(ConnectionManager::class)->connection();
            $import = $db->table(Transfers::TABLE)->where('id', $id)->first();
            self::assertNotNull($import);
            $db->table(CsvImports::TABLE)->where('id', $import['import_id'])
                ->update(['handler' => 'App\\Modules\\Transfers\\WorkspaceRecordsImport']);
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

    /**
     * @param array<string, string> $names
     * @return array<string, mixed>
     */
    private function createAccount(string $name, bool $bootstrap = false, array $names = []): array
    {
        $csrf = $this->data($this->send($name, 'GET', '/accounts/csrf'))['csrf'];
        self::assertIsString($csrf);
        $this->csrf[$name] = $csrf;
        $email = $name . '@example.test';
        $token = $this->app->container()->get(Accounts::class)->invite($email, $bootstrap);
        $body = $names + ['first_name' => $name, 'token' => $token, 'password' => self::PASSWORD];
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

    /** @return array{int, string} */
    private function defineDatabaseRole(string $role, string $json): array
    {
        $file = \tempnam(\sys_get_temp_dir(), 'lphp-role-');
        self::assertIsString($file);
        try {
            \file_put_contents($file, $json);

            return $this->roleCommand('set', $role, $file);
        } finally {
            \unlink($file);
        }
    }

    /** @return array{int, string} */
    private function roleCommand(string $action, string ...$arguments): array
    {
        $stream = \fopen('php://memory', 'r+');
        self::assertIsResource($stream);
        $container = $this->app->container();
        try {
            $status = (new ConsoleKernel(
                $container->get(CommandRegistry::class),
                $container->get(CommandDispatcher::class),
                $container->get(HookEngine::class),
                $container->get(ErrorHandler::class),
                new Output($stream),
            ))->handle(ExecutionContext::cli(\array_values(['laika', 'accounts:role:' . $action, ...$arguments])));
            \rewind($stream);

            return [$status, \trim((string) \stream_get_contents($stream))];
        } finally {
            \fclose($stream);
        }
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
