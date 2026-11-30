<?php

declare(strict_types=1);

namespace App\Engine\Auth;

/**
 * Carries the current, verified tenant into synchronous services and jobs.
 * The caller must resolve membership before entering the context.
 */
final class TenantContext
{
    private ?TenantScope $current = null;

    public function current(): ?TenantScope
    {
        return $this->current;
    }

    public function require(): TenantScope
    {
        return $this->current ?? throw new \LogicException('This operation requires a verified tenant context.');
    }

    /**
     * @template T
     * @param \Closure(TenantScope): T $operation
     * @return T
     */
    public function run(TenantScope $scope, \Closure $operation): mixed
    {
        $previous = $this->current;
        $this->current = $scope;
        try {
            return $operation($scope);
        } finally {
            $this->current = $previous;
        }
    }
}
