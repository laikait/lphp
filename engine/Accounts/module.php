<?php

declare(strict_types=1);

use App\Engine\Accounts\AccountEndpoints;
use App\Engine\Accounts\AccountRoles;
use App\Engine\Accounts\Accounts;
use App\Engine\Accounts\BootstrapAdmin;
use App\Engine\Accounts\RoleCommands;
use App\Engine\Accounts\SocialSignIn;
use App\Engine\Auth\AccessCollector;
use App\Engine\Auth\UserProvider;
use App\Engine\Cli\CommandCollector;
use App\Engine\Container\Container;
use App\Engine\Container\ServiceRegistrar;
use App\Engine\Module\LegacyFeature;
use App\Engine\Module\ModuleContext;
use App\Engine\Routing\RouteCollector;
use App\Engine\Schema\Field;
use App\Engine\Schema\Schema;

return static function (ModuleContext $module): void {
    $module->name('Accounts')
            ->version('1.0.0')
            ->description('SQL-backed accounts, invitations, and account security.');
    $module->config(['routes' => true, 'public_registration' => false]);
    $module->configSchema(Schema::of('Accounts', Field::bool('routes'), Field::bool('public_registration')));
    $module->services(static function (ServiceRegistrar $services): void {
        LegacyFeature::singleton($services, AccountRoles::class);
        LegacyFeature::singleton($services, Accounts::class);
        $services->singleton(UserProvider::class, static fn(Container $container): Accounts => $container->get(Accounts::class));
    });
    $module->access(static function (AccessCollector $access): void {
        $access->capability('accounts.manage', 'Invite members, manage account access, and manage administrator roles.');
        $access->role(Accounts::ADMIN, ['accounts.manage']);
        $access->role(Accounts::MEMBER);
    });
    $module->commands(static function (CommandCollector $commands): void {
        $commands->add('accounts:bootstrap', BootstrapAdmin::class)
            ->describe('Generate a one-time invitation for the initial administrator.')
            ->argument('email', 'Email address of the initial administrator.')
            ->option('url', 'Public application URL for this invitation, including any subdirectory.');
        $commands->add('accounts:role:set', [RoleCommands::class, 'set'])
            ->describe('Create or update a database role from an access JSON file.')
            ->argument('role', 'Role name.')
            ->argument('file', 'Path to the access JSON file.');
        $commands->add('accounts:role:list', [RoleCommands::class, 'listing'])
            ->describe('List database roles and their declared capabilities.');
        $commands->add('accounts:role:grant', [RoleCommands::class, 'grant'])
            ->describe('Assign a database role to an account.')
            ->argument('email', 'Email address of the account.')
            ->argument('role', 'Database role name.');
        $commands->add('accounts:role:revoke', [RoleCommands::class, 'revoke'])
            ->describe('Remove a database role from an account.')
            ->argument('email', 'Email address of the account.')
            ->argument('role', 'Database role name.');
    });
    if (!$module->optionEnabled('routes', true)) {
        return;
    }

    $module->routes(static function (RouteCollector $routes): void {
        $routes->group('/auth/{provider}', static function (RouteCollector $routes): void {
            $routes->get('', [SocialSignIn::class, 'redirect'])->name('redirect');
            $routes->get('/callback', [SocialSignIn::class, 'callback'])->name('callback');
            // Apple posts from its own site. The OAuth state authenticates the callback.
            $routes->post('/callback', [SocialSignIn::class, 'callback'])->name('callback.post')->meta(['csrf' => false]);
        }, name: 'social.', meta: ['rate_limit' => '30/1m']);

        $routes->group('/accounts', static function (RouteCollector $routes): void {
            $routes->get('/csrf', [AccountEndpoints::class, 'csrf'])->name('accounts.csrf');
            $routes->post('/sign-in', [AccountEndpoints::class, 'signIn'])->name('accounts.sign-in')->meta(['rate_limit' => '20/1m']);
            $routes->get('/challenge', [AccountEndpoints::class, 'challengeForm'])->name(AccountEndpoints::CHALLENGE_FORM);
            $routes->post('/challenge', [AccountEndpoints::class, 'challenge'])->name('accounts.challenge')->meta(['rate_limit' => '15/1m']);
            $routes->post('/register', [AccountEndpoints::class, 'register'])->name('accounts.register')->meta(['rate_limit' => '5/1m']);
            $routes->get('/accept', [AccountEndpoints::class, 'acceptForm'])->name('accounts.accept');
            $routes->post('/accept', [AccountEndpoints::class, 'accept'])->name('accounts.accept.submit')->meta(['rate_limit' => '10/1m']);
            $routes->post('/password/forgot', [AccountEndpoints::class, 'forgot'])->name('accounts.password.forgot')->meta(['rate_limit' => '10/1m']);
            $routes->get('/password/reset', [AccountEndpoints::class, 'resetForm'])->name('password.reset');
            $routes->post('/password/reset', [AccountEndpoints::class, 'reset'])->name('accounts.password.reset.submit')->meta(['rate_limit' => '10/1m']);
            $routes->get('/email/verify', [AccountEndpoints::class, 'verifyForm'])->name('email.verify');
            $routes->post('/email/verify', [AccountEndpoints::class, 'verify'])->name('accounts.email.verify.submit')->meta(['rate_limit' => '10/1m']);
            $routes->group('/me', static function (RouteCollector $routes): void {
                $routes->get('', [AccountEndpoints::class, 'me'])->name('show');
                $routes->patch('', [AccountEndpoints::class, 'profile'])->name('update');
                $routes->post('/sign-out', [AccountEndpoints::class, 'signOut'])->name('sign-out');
                $routes->post('/password', [AccountEndpoints::class, 'changePassword'])->name('password')->meta(['rate_limit' => '10/1m']);
                $routes->post('/email/send', [AccountEndpoints::class, 'sendVerification'])->name('email.send')->meta(['rate_limit' => '5/1m']);
                $routes->post('/totp/begin', [AccountEndpoints::class, 'beginTotp'])->name('totp.begin')->meta(['rate_limit' => '5/1m']);
                $routes->post('/totp/confirm', [AccountEndpoints::class, 'confirmTotp'])->name('totp.confirm')->meta(['rate_limit' => '10/1m']);
                $routes->post('/totp/recovery', [AccountEndpoints::class, 'recovery'])->name('totp.recovery')->meta(['rate_limit' => '5/1m']);
                $routes->post('/totp/disable', [AccountEndpoints::class, 'disableTotp'])->name('totp.disable')->meta(['rate_limit' => '5/1m']);
            }, name: 'accounts.me.', meta: ['auth' => true]);
            $routes->group('/admin', static function (RouteCollector $routes): void {
                $routes->get('', [AccountEndpoints::class, 'adminList'])->name('index');
                $routes->post('/invite', [AccountEndpoints::class, 'invite'])->name('invite')->meta(['rate_limit' => '10/1m']);
                $routes->post('/{id}/promote', [AccountEndpoints::class, 'promote'])->name('promote')->meta(['rate_limit' => '10/1m']);
                $routes->post('/{id}/demote', [AccountEndpoints::class, 'demote'])->name('demote')->meta(['rate_limit' => '10/1m']);
                $routes->post('/{id}/suspend', [AccountEndpoints::class, 'suspend'])->name('suspend')->meta(['rate_limit' => '10/1m']);
                $routes->post('/{id}/reactivate', [AccountEndpoints::class, 'reactivate'])->name('reactivate')->meta(['rate_limit' => '10/1m']);
            }, name: 'accounts.admin.', meta: ['can' => 'accounts.manage']);
        }, meta: ['openapi' => false]);
    });
};
