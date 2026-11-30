<?php

declare(strict_types=1);

namespace App\Modules\Accounts;

use App\Engine\Cli\Output;
use App\Engine\Container\Container;
use App\Engine\Routing\AppUrl;
use App\Engine\Routing\Router;
use App\Engine\Routing\RoutingException;
use App\Engine\Security\Signer;

final class BootstrapAdmin
{
    public function __construct(
        private readonly Accounts $accounts,
        private readonly Signer $signer,
    ) {}

    public function __invoke(string $email, Output $output, Container $container, ?string $url = null): int
    {
        if (!$this->signer->isConfigured()) {
            $output->error('Set APP_KEY before creating an administrator invitation.');

            return 1;
        }

        try {
            $urls = $url === null ? $container->get(AppUrl::class) : new AppUrl($url, $container->get(Router::class));
            if (!$urls->isConfigured()) {
                $output->error('Set APP_URL or app.url, or pass --url=https://example.com.');

                return 1;
            }
            $urls->route('accounts.accept');
        } catch (RoutingException $failure) {
            $output->error($failure->getMessage());

            return 1;
        }

        $token = $this->accounts->invite($email, bootstrap: true);
        $output->line($urls->route('accounts.accept', ['token' => $token]));

        return 0;
    }
}
