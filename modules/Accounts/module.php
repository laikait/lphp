<?php

declare(strict_types=1);

use App\Engine\Auth\AccessCollector;
use App\Engine\Auth\UserProvider;
use App\Engine\Cli\CommandCollector;
use App\Engine\Container\Container;
use App\Engine\Container\ServiceRegistrar;
use App\Engine\Module\ModuleContext;
use App\Engine\Routing\RouteCollector;
use App\Modules\Accounts\AccountEndpoints;
use App\Modules\Accounts\Accounts;
use App\Modules\Accounts\BootstrapAdmin;

return static function (ModuleContext $module): void {
    $module->name('Accounts')->version('1.0.0')->description('SQL-backed accounts, invitations, and account security.');
    $module->config(['public_registration' => false]);
    $module->services(static function (ServiceRegistrar $services): void {
        $services->singleton(Accounts::class);
        $services->singleton(UserProvider::class, static fn(Container $container): Accounts => $container->get(Accounts::class));
    });
    $module->access(static function (AccessCollector $access): void {
        $access->capability('accounts.manage', 'Invite members, list accounts, and grant administrator access.');
        $access->role(Accounts::ADMIN, ['accounts.manage']);
        $access->role(Accounts::MEMBER);
    });
    $module->commands(static function (CommandCollector $commands): void {
        $commands->add('accounts:bootstrap', BootstrapAdmin::class)
            ->describe('Generate a one-time invitation for the initial administrator.')
            ->argument('email', 'Email address of the initial administrator.');
    });
    $module->routes(static function (RouteCollector $routes): void {
        $routes->group('/accounts', static function (RouteCollector $routes): void {
            $routes->get('/csrf', [AccountEndpoints::class, 'csrf']);
            $routes->post('/sign-in', [AccountEndpoints::class, 'signIn'])->meta(['rate_limit' => '20/1m']);
            $routes->post('/challenge', [AccountEndpoints::class, 'challenge'])->meta(['rate_limit' => '15/1m']);
            $routes->post('/register', [AccountEndpoints::class, 'register'])->meta(['rate_limit' => '5/1m']);
            $routes->get('/accept', [AccountEndpoints::class, 'acceptForm'])->name('accounts.accept');
            $routes->post('/accept', [AccountEndpoints::class, 'accept'])->meta(['rate_limit' => '10/1m']);
            $routes->post('/password/forgot', [AccountEndpoints::class, 'forgot'])->meta(['rate_limit' => '10/1m']);
            $routes->get('/password/reset', [AccountEndpoints::class, 'resetForm'])->name('password.reset');
            $routes->post('/password/reset', [AccountEndpoints::class, 'reset'])->meta(['rate_limit' => '10/1m']);
            $routes->get('/email/verify', [AccountEndpoints::class, 'verifyForm'])->name('email.verify');
            $routes->post('/email/verify', [AccountEndpoints::class, 'verify'])->meta(['rate_limit' => '10/1m']);
            $routes->group('/me', static function (RouteCollector $routes): void {
                $routes->get('', [AccountEndpoints::class, 'me']);
                $routes->patch('', [AccountEndpoints::class, 'profile']);
                $routes->post('/sign-out', [AccountEndpoints::class, 'signOut']);
                $routes->post('/password', [AccountEndpoints::class, 'changePassword'])->meta(['rate_limit' => '10/1m']);
                $routes->post('/email/send', [AccountEndpoints::class, 'sendVerification'])->meta(['rate_limit' => '5/1m']);
                $routes->post('/totp/begin', [AccountEndpoints::class, 'beginTotp'])->meta(['rate_limit' => '5/1m']);
                $routes->post('/totp/confirm', [AccountEndpoints::class, 'confirmTotp'])->meta(['rate_limit' => '10/1m']);
                $routes->post('/totp/recovery', [AccountEndpoints::class, 'recovery'])->meta(['rate_limit' => '5/1m']);
                $routes->post('/totp/disable', [AccountEndpoints::class, 'disableTotp'])->meta(['rate_limit' => '5/1m']);
            }, meta: ['auth' => true]);
            $routes->group('/admin', static function (RouteCollector $routes): void {
                $routes->get('', [AccountEndpoints::class, 'adminList']);
                $routes->post('/invite', [AccountEndpoints::class, 'invite'])->meta(['rate_limit' => '10/1m']);
                $routes->post('/{id}/promote', [AccountEndpoints::class, 'promote'])->meta(['rate_limit' => '10/1m']);
            }, meta: ['can' => 'accounts.manage']);
        }, meta: ['openapi' => false]);
    });
};
