<?php

declare(strict_types=1);

namespace App\Modules\Accounts;

use App\Engine\Cli\Output;
use App\Engine\Routing\AppUrl;
use App\Engine\Security\Signer;

final class BootstrapAdmin
{
    public function __construct(
        private readonly Accounts $accounts,
        private readonly AppUrl $urls,
        private readonly Signer $signer,
    ) {}

    public function __invoke(string $email, Output $output): int
    {
        if (!$this->signer->isConfigured()) {
            $output->error('Set APP_KEY before creating an administrator invitation.');

            return 1;
        }
        $this->urls->route('accounts.accept');
        $token = $this->accounts->invite($email, bootstrap: true);
        $output->line($this->urls->route('accounts.accept', ['token' => $token]));

        return 0;
    }
}
