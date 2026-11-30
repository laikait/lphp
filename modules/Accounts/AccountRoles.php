<?php

declare(strict_types=1);

namespace App\Modules\Accounts;

use App\Engine\Auth\Authorizer;
use App\Engine\Auth\Capability;
use App\Engine\Database\Connection;
use App\Engine\Database\ConnectionManager;
use App\Engine\Workflow\UniqueClaim;

final class AccountRoles
{
    public const DEFINITIONS = 'starter_account_role_definitions';
    public const SOURCE = 'database';

    public function __construct(
        private readonly ConnectionManager $connections,
        private readonly Authorizer $authorizer,
    ) {}

    public function save(string $role, string $json): void
    {
        self::validateName($role);
        if ($this->authorizer->hasDeclaredRole($role)) {
            throw new \DomainException(\sprintf('The role "%s" is defined in a module.', $role));
        }

        foreach (self::permissions($json) as $capability => $_) {
            if (!$this->authorizer->hasCapability($capability)) {
                throw new \DomainException(\sprintf('No module declares the capability "%s".', $capability));
            }
        }

        $now = \time();
        $this->connections->connection()->table(self::DEFINITIONS)->upsert(
            [['role' => $role, 'access' => $json, 'created_at' => $now, 'updated_at' => $now]],
            uniqueBy: ['role'],
            update: ['access', 'updated_at'],
        );
    }

    /** @return array<string, list<string>> */
    public function listing(): array
    {
        $roles = [];
        foreach ($this->connections->connection()->table(self::DEFINITIONS)->orderBy('role')->get() as $row) {
            $roles[(string) $row['role']] = $this->enabledGrants($row['access']);
        }

        return $roles;
    }

    /**
     * Include every assigned name even when its definition is missing. A stored
     * role must never turn into a same-named code role with different grants.
     *
     * @param list<string> $roles
     * @return array<string, list<string>>
     */
    public function grantsFor(array $roles): array
    {
        if ($roles === []) {
            return [];
        }

        $grants = \array_fill_keys($roles, []);
        foreach ($this->connections->connection()->table(self::DEFINITIONS)->whereIn('role', $roles)->get() as $row) {
            $role = (string) $row['role'];
            if (isset($grants[$role])) {
                $grants[$role] = $this->enabledGrants($row['access']);
            }
        }

        return $grants;
    }

    public function grant(string $email, string $role): bool
    {
        self::validateName($role);
        if ($this->authorizer->hasDeclaredRole($role)) {
            throw new \DomainException(\sprintf('The role "%s" is defined in a module.', $role));
        }

        $email = Accounts::validEmail($email);

        return $this->connections->connection()->transaction(function (Connection $db) use ($email, $role): bool {
            $definition = $db->table(self::DEFINITIONS)->where('role', $role)->first();
            if (($definition['role'] ?? null) !== $role) {
                throw new \DomainException(\sprintf('No database role named "%s" exists.', $role));
            }

            $id = self::accountId($db, $email);
            if (UniqueClaim::insert($db, Accounts::ROLES, [
                'account_id' => $id,
                'role' => $role,
                'role_source' => self::SOURCE,
                'created_at' => \time(),
            ])) {
                self::invalidateSessions($db, $id);

                return true;
            }

            $assignment = $db->table(Accounts::ROLES)->where('account_id', $id)->where('role', $role)->first();
            if (($assignment['role_source'] ?? null) !== self::SOURCE) {
                throw new \DomainException(\sprintf('This account already has a code-defined assignment for "%s".', $role));
            }

            return false;
        }, retries: 2);
    }

    public function revoke(string $email, string $role): bool
    {
        self::validateName($role);
        $email = Accounts::validEmail($email);

        return $this->connections->connection()->transaction(static function (Connection $db) use ($email, $role): bool {
            $id = self::accountId($db, $email);
            $removed = $db->table(Accounts::ROLES)->where('account_id', $id)->where('role', $role)
                ->where('role_source', self::SOURCE)->delete() === 1;
            if ($removed) {
                self::invalidateSessions($db, $id);
            }

            return $removed;
        }, retries: 2);
    }

    private static function validateName(string $role): void
    {
        if (\strlen($role) > 40 || \trim($role) !== $role || !Capability::isAskable($role)) {
            throw new \DomainException('Use a lowercase role name of up to 40 characters, such as support or support.manager.');
        }
    }

    private static function accountId(Connection $db, string $email): string
    {
        $account = $db->table(Accounts::USERS)->where('email', $email)->select('id', 'email')->first();
        if (($account['email'] ?? null) !== $email || !\is_string($id = $account['id'] ?? null)) {
            throw new \DomainException(\sprintf('No account for "%s" exists.', $email));
        }

        return $id;
    }

    private static function invalidateSessions(Connection $db, string $id): void
    {
        $db->table(Accounts::USERS)->where('id', $id)->update(['session_nonce' => \bin2hex(\random_bytes(16))]);
    }

    /** @return list<string> */
    private function enabledGrants(mixed $json): array
    {
        if (!\is_string($json)) {
            return [];
        }

        try {
            $permissions = self::permissions($json);
        } catch (\DomainException) {
            return [];
        }

        $grants = [];
        foreach ($permissions as $capability => $allowed) {
            if ($allowed && $this->authorizer->hasCapability($capability)) {
                $grants[] = $capability;
            }
        }

        return $grants;
    }

    /** @return array<string, bool> */
    private static function permissions(string $json): array
    {
        try {
            $access = \json_decode($json, depth: 32, flags: \JSON_THROW_ON_ERROR);
        } catch (\JsonException $failure) {
            throw new \DomainException('The role access file must contain valid JSON.', previous: $failure);
        }

        if (!$access instanceof \stdClass) {
            throw new \DomainException('Role access must be a JSON object.');
        }

        return self::flatten($access, '');
    }

    /** @return array<string, bool> */
    private static function flatten(\stdClass $access, string $prefix): array
    {
        $permissions = [];
        foreach (\get_object_vars($access) as $name => $value) {
            if (\preg_match('/\A[a-z0-9]+(?:[_-][a-z0-9]+)*\z/', (string) $name) !== 1) {
                throw new \DomainException('Use lowercase capability segments as role access keys.');
            }

            $capability = $prefix === '' ? (string) $name : $prefix . '.' . $name;
            if ($value instanceof \stdClass) {
                $permissions += self::flatten($value, $capability);
            } elseif (\is_bool($value) && Capability::isAskable($capability)) {
                $permissions[$capability] = $value;
            } else {
                throw new \DomainException(\sprintf('Role access for "%s" must be an object or a boolean capability value.', $capability));
            }
        }

        return $permissions;
    }
}
