<?php

declare(strict_types=1);

namespace App\Engine\Auth;

/** Optional atomic consumption for providers sharing recovery codes across processes. */
interface AtomicRecoveryCodes
{
    /** Remove the matching stored hash exactly once, leaving any other hashes in place. */
    public function consumeRecoveryHash(Account $account, string $hash): bool;
}
