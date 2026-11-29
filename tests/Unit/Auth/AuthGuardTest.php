<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth;

use App\Engine\Auth\AuthGuard;
use App\Engine\Routing\Route;
use App\Engine\Routing\RoutingException;
use App\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Reading what a route asks for.
 *
 * Small and worth having on its own: every decision the guard makes starts
 * here, and "the metadata was spelled slightly differently" is the failure that
 * turns a protected route into a public one without anything looking wrong.
 */
final class AuthGuardTest extends TestCase
{
    /** @param array<string, mixed> $meta */
    private function route(array $meta): Route
    {
        return (new Route('GET', '/x', static fn(): string => 'x'))->meta($meta);
    }

    public function test_one_capability_may_be_written_as_a_string(): void
    {
        self::assertSame(['invoice.void'], AuthGuard::capabilitiesFor($this->route(['can' => 'invoice.void'])));
    }

    public function test_several_may_be_written_as_a_list(): void
    {
        self::assertSame(
            ['invoice.void', 'invoice.issue'],
            AuthGuard::capabilitiesFor($this->route(['can' => ['invoice.void', 'invoice.issue']])),
        );
    }

    public function test_nothing_declared_is_no_capabilities(): void
    {
        self::assertSame([], AuthGuard::capabilitiesFor($this->route([])));
    }

    /** @return array<string, array{string, mixed}> */
    public static function invalidMetadata(): array
    {
        return [
            'empty permission' => ['can', ''],
            'null permission' => ['can', null],
            'boolean permission' => ['can', true],
            'empty list' => ['can', []],
            'partially invalid list' => ['can', ['invoice.void', '', null, 7]],
            'string auth' => ['auth', 'yes'],
            'integer auth' => ['auth', 1],
        ];
    }

    #[DataProvider('invalidMetadata')]
    public function test_access_metadata_is_rejected_during_registration(string $key, mixed $value): void
    {
        $this->expectException(RoutingException::class);
        $this->expectExceptionMessage('metadata "' . $key . '"');

        $this->route([$key => $value]);
    }

    /** A capability implies a login: checking one against a guest is a login prompt. */
    public function test_a_capability_makes_a_route_protected_without_saying_auth(): void
    {
        self::assertTrue(AuthGuard::isProtected($this->route(['can' => 'invoice.void'])));
        self::assertTrue(AuthGuard::isProtected($this->route(['auth' => true])));
        self::assertFalse(AuthGuard::isProtected($this->route([])));
    }

    public function test_auth_can_be_explicitly_disabled(): void
    {
        self::assertFalse(AuthGuard::isProtected($this->route(['auth' => false])));
    }
}
