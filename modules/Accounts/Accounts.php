<?php

declare(strict_types=1);

namespace App\Modules\Accounts;

use App\Engine\Auth\Account;
use App\Engine\Auth\AtomicRecoveryCodes;
use App\Engine\Auth\EmailVerifiable;
use App\Engine\Auth\Identity;
use App\Engine\Auth\Password;
use App\Engine\Auth\PasswordResettable;
use App\Engine\Auth\Social\SocialAccounts;
use App\Engine\Auth\Social\SocialUser;
use App\Engine\Auth\TwoFactorAccounts;
use App\Engine\Auth\UserProvider;
use App\Engine\Database\Connection;
use App\Engine\Database\ConnectionManager;
use App\Engine\Database\Query\QueryBuilder;
use App\Engine\Http\HttpException;
use App\Engine\Security\Encrypter;
use App\Engine\Security\Secret;
use App\Engine\Workflow\UniqueClaim;

final class Accounts implements UserProvider, PasswordResettable, EmailVerifiable, TwoFactorAccounts, AtomicRecoveryCodes, SocialAccounts
{
    public const USERS = 'starter_accounts';
    public const ROLES = 'starter_account_roles';
    public const INVITES = 'starter_account_invites';
    public const SOCIAL_LINKS = 'starter_account_social_links';
    public const ADMIN = 'accounts.admin';
    public const MEMBER = 'accounts.member';
    public const NAME_FIELDS = ['first_name', 'middle_name', 'last_name'];

    public function __construct(
        private readonly ConnectionManager $connections,
        private readonly Password $password,
        private readonly Encrypter $encrypter,
        private readonly AccountRoles $roleDefinitions,
    ) {}

    public function describe(): string
    {
        return 'SQL accounts starter';
    }

    public function byId(string $id): ?Account
    {
        return $this->account($this->user($id)->first());
    }

    public function byLogin(string $login): ?Account
    {
        return $this->account($this->db()->table(self::USERS)->where('email', self::normalizeEmail($login))->first());
    }

    public function findBySocial(string $provider, string $id): ?Account
    {
        $link = $this->db()->table(self::SOCIAL_LINKS)->where('identity_key', self::socialKey($provider, $id))->first();

        return $link === null ? null : $this->byId((string) $link['account_id']);
    }

    public function findByEmail(string $email): ?Account
    {
        $account = $this->byLogin($email);

        // An address claimed during local signup must be verified here before
        // another sign-in method can attach itself to that account.
        return $account !== null
            && $account->active
            && $this->isEmailVerified($account)
            && $this->emailFor($account) === self::normalizeEmail($email) ? $account : null;
    }

    public function linkSocial(Account $account, SocialUser $user): void
    {
        if (!$user->emailVerified || $user->email === null
            || $this->findByEmail($user->email)?->identity->id !== $account->identity->id) {
            throw HttpException::forbidden('Both accounts must have the same verified email address.');
        }

        $this->saveSocialLink($this->db(), $account, self::socialKey($user->provider, $user->id));
    }

    public function createFromSocial(SocialUser $user): Account
    {
        if (!$user->emailVerified || $user->email === null) {
            throw HttpException::forbidden('A verified email address is required to register.');
        }

        $key = self::socialKey($user->provider, $user->id);
        $email = self::validEmail($user->email);
        $givenName = self::socialName($user->raw['given_name'] ?? null);
        $names = [
            'first_name' => $givenName ?? self::socialName($user->name) ?? \explode('@', $email, 2)[0],
            'middle_name' => $givenName === null ? null : self::socialName($user->raw['middle_name'] ?? null),
            'last_name' => $givenName === null ? null : self::socialName($user->raw['family_name'] ?? null),
        ];
        $record = $this->newAccount($email, $names, null) + ['verified_at' => \time()];

        return $this->db()->transaction(function (Connection $db) use ($record, $key): Account {
            $account = $this->create($db, $record, self::MEMBER);
            $this->saveSocialLink($db, $account, $key);

            return $account;
        }, retries: 2);
    }

    public function register(string $email, string $name, Secret $password, ?string $middleName = null, ?string $lastName = null): Account
    {
        $record = $this->newAccount(self::validEmail($email), self::names($name, $middleName, $lastName), $password);

        return $this->db()->transaction(fn(Connection $db): Account => $this->create($db, $record, self::MEMBER));
    }

    public function invite(string $email, bool $bootstrap = false): string
    {
        $email = self::validEmail($email);
        $token = \bin2hex(\random_bytes(32));
        $hash = \hash('sha256', $token);
        $now = \time();
        $invite = ['token_hash' => $hash, 'email' => $email, 'expires_at' => $now + 86400];
        $db = $this->db();
        if (!$bootstrap) {
            $db->table(self::INVITES)->insert(['id' => $hash, 'role' => self::MEMBER, 'created_at' => $now] + $invite);

            return $token;
        }
        if (!UniqueClaim::insert($db, self::INVITES, ['id' => 'initial-admin', 'role' => self::ADMIN, 'created_at' => $now] + $invite)
            && $db->table(self::INVITES)->where('id', 'initial-admin')->whereNull('used_at')
                ->where('expires_at', '<=', $now)->update($invite) !== 1) {
            throw new \DomainException('An initial administrator invitation is already active or was redeemed.');
        }

        return $token;
    }

    public function accept(#[\SensitiveParameter] string $token, string $name, Secret $password, ?string $middleName = null, ?string $lastName = null): Account
    {
        $hash = \hash('sha256', $token);
        $db = $this->db();
        $entry = $db->table(self::INVITES)->where('token_hash', $hash)->whereNull('used_at');
        $invitation = $entry->where('expires_at', '>', \time())->first();
        if ($invitation === null) {
            throw HttpException::notFound();
        }
        $record = $this->newAccount((string) $invitation['email'], self::names($name, $middleName, $lastName), $password);

        return $db->transaction(function (Connection $db) use ($entry, $record, $invitation): Account {
            $now = \time();
            if ($entry->where('expires_at', '>', $now)->update(['used_at' => $now]) !== 1) {
                throw HttpException::notFound();
            }

            return $this->create($db, $record + ['verified_at' => $now], (string) $invitation['role']);
        });
    }

    public function profile(Account $account, string $name, ?string $middleName = null, ?string $lastName = null): void
    {
        $this->user($account->identity->id)->update(self::names($name, $middleName, $lastName));
    }

    /** @param array<string, ?string> $parts */
    public function updateNameParts(Account $account, array $parts): void
    {
        $updates = [];
        foreach (self::NAME_FIELDS as $field) {
            if (\array_key_exists($field, $parts)) {
                $updates[$field] = $field === 'first_name'
                    ? self::firstName($parts[$field])
                    : self::namePart($parts[$field], $field);
            }
        }
        if ($updates === []) {
            throw HttpException::badRequest('Send at least one name field.');
        }

        $this->user($account->identity->id)->update($updates);
    }

    public function promote(string $id): void
    {
        if ($this->byId($id) === null) {
            throw HttpException::notFound();
        }
        $this->db()->transaction(function (Connection $db) use ($id): void {
            if (UniqueClaim::insert($db, self::ROLES, ['account_id' => $id, 'role' => self::ADMIN, 'created_at' => \time()])) {
                $this->user($id)->update(['session_nonce' => \bin2hex(\random_bytes(16))]);
            }
        });
    }

    public function demote(string $id): void
    {
        $this->reduceAccess($id, suspend: false);
    }

    public function suspend(string $id): void
    {
        $this->reduceAccess($id, suspend: true);
    }

    public function reactivate(string $id): void
    {
        $user = $this->user($id);

        if (!$user->exists()) {
            throw HttpException::notFound();
        }

        $user->where('active', false)->update(['active' => true, 'session_nonce' => \bin2hex(\random_bytes(16))]);
    }

    /** @return list<array<string, mixed>> */
    public function listing(int $offset): array
    {
        $rows = $this->db()->table(self::USERS)
            ->select('id', 'email', 'first_name', 'middle_name', 'last_name', 'verified_at', 'active')
            ->orderBy('id')->limit(100)->offset($offset)->get();

        return \array_map(static fn(array $row): array => $row + ['name' => self::displayName($row)], $rows);
    }

    public function emailFor(Account $account): ?string
    {
        $email = $account->identity->attribute('email');

        return \is_string($email) ? $email : null;
    }

    public function resetPassword(Account $account, string $passwordHash): void
    {
        $user = $this->user($account->identity->id);
        $row = $user->first();
        $nonce = $row['session_nonce'] ?? null;
        $current = $nonce === null ? $user->whereNull('session_nonce') : $user->where('session_nonce', $nonce);
        if (!$account->active || ($account->passwordHash === null && !$this->isEmailVerified($account))
            || $row === null || self::sessionRevision($row) !== $account->sessionRevision
            || $current->where('active', true)->where('password_hash', $account->passwordHash ?? '')->update(['password_hash' => $passwordHash]) !== 1) {
            throw new HttpException(409, 'The account password changed. Request a new password reset or sign in again.');
        }
    }

    public function isEmailVerified(Account $account): bool
    {
        return $account->identity->attribute('email_verified') === true;
    }

    public function markEmailVerified(Account $account): void
    {
        $this->user($account->identity->id)->whereNull('verified_at')->update(['verified_at' => \time()]);
    }

    public function twoFactorSecret(Account $account): ?string
    {
        $id = $account->identity->id;
        $secret = $this->user($id)->first()['totp_secret'] ?? null;

        return $secret === null ? null : ($this->encrypter->decrypt((string) $secret, 'accounts.totp:' . $id)
            ?? throw new \RuntimeException('The enrolled two-factor secret could not be decrypted.'));
    }

    public function lastTwoFactorStep(Account $account): ?int
    {
        $step = $this->user($account->identity->id)->first()['totp_step'] ?? null;

        return $step === null ? null : (int) $step;
    }

    public function recordTwoFactorStep(Account $account, int $step): void
    {
        $updated = $this->user($account->identity->id)->whereNotNull('totp_secret')
            ->where(static fn(QueryBuilder $query): QueryBuilder => $query->whereNull('totp_step')->orWhere('totp_step', '<', $step))
            ->update(['totp_step' => $step]);
        if ($updated !== 1) {
            throw new HttpException(409, 'The two-factor code was already consumed or the enrollment changed.');
        }
    }

    public function recoveryCodes(Account $account): array
    {
        return self::decodeRecoveryHashes($this->user($account->identity->id)->first()['recovery_hashes'] ?? null);
    }

    public function replaceRecoveryCodes(Account $account, array $hashes): void
    {
        $this->user($account->identity->id)->whereNotNull('totp_secret')
            ->update(['recovery_hashes' => \json_encode(\array_values($hashes), \JSON_THROW_ON_ERROR)]);
    }

    public function consumeRecoveryHash(Account $account, string $hash): bool
    {
        $user = $this->user($account->identity->id)->whereNotNull('totp_secret');
        for ($attempt = 0; $attempt < 16; ++$attempt) {
            $stored = $user->first()['recovery_hashes'] ?? null;
            $hashes = self::decodeRecoveryHashes($stored);
            $position = \array_search($hash, $hashes, true);
            if ($position === false) {
                return false;
            }
            unset($hashes[$position]);
            if ($user->where('recovery_hashes', $stored)
                ->update(['recovery_hashes' => \json_encode(\array_values($hashes), \JSON_THROW_ON_ERROR)]) === 1) {
                return true;
            }
        }

        return false;
    }

    public function enableTwoFactor(Account $account, string $secret, array $recoveryHashes): void
    {
        $id = $account->identity->id;
        $updated = $this->user($id)->whereNull('totp_secret')->update([
            'totp_secret' => $this->encrypter->encrypt($secret, 'accounts.totp:' . $id),
            'totp_step' => null,
            'recovery_hashes' => \json_encode($recoveryHashes, \JSON_THROW_ON_ERROR),
        ]);
        if ($updated !== 1) {
            throw new HttpException(409, 'Two-factor authentication is already enabled.');
        }
    }

    public function disableTwoFactor(Account $account): void
    {
        $this->user($account->identity->id)->update(['totp_secret' => null, 'totp_step' => null, 'recovery_hashes' => null]);
    }

    public static function validEmail(string $email): string
    {
        $email = self::normalizeEmail($email);
        if (\strlen($email) > 254 || !\filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            throw HttpException::badRequest('Send a valid email address.');
        }

        return $email;
    }

    public static function validPassword(#[\SensitiveParameter] string $password): Secret
    {
        if (\strlen($password) < 12 || \strlen($password) > 72 || \str_contains($password, "\0")) {
            throw HttpException::badRequest('Use a password between 12 and 72 bytes.');
        }

        return new Secret($password);
    }

    private static function normalizeEmail(string $email): string
    {
        return \mb_strtolower(\trim($email));
    }

    private function saveSocialLink(Connection $db, Account $account, string $key): void
    {
        $id = $account->identity->id;
        if (!UniqueClaim::insert($db, self::SOCIAL_LINKS, ['identity_key' => $key, 'account_id' => $id, 'created_at' => \time()])
            && !$db->table(self::SOCIAL_LINKS)->where('identity_key', $key)->where('account_id', $id)->exists()) {
            throw new HttpException(409, 'This provider identity is already linked to another account.');
        }
    }

    private static function socialKey(string $provider, string $id): string
    {
        if ($provider === '' || $id === '') {
            throw HttpException::forbidden('The sign-in provider did not supply an account identity.');
        }

        // Subject identifiers are case-sensitive even on databases with a
        // case-insensitive collation. The length delimits the provider name.
        return \hash('sha256', \strlen($provider) . ':' . $provider . $id);
    }

    private static function socialName(mixed $value): ?string
    {
        $name = \is_string($value) ? \trim($value) : '';

        return $name === '' ? null : \mb_substr($name, 0, 120);
    }

    /** @return list<string> */
    private static function decodeRecoveryHashes(mixed $encoded): array
    {
        $hashes = \is_string($encoded) ? \json_decode($encoded, true, flags: \JSON_THROW_ON_ERROR) : [];
        if (!\is_array($hashes) || !\array_is_list($hashes)) {
            throw new \RuntimeException('The stored two-factor recovery codes are invalid.');
        }
        foreach ($hashes as $hash) {
            if (!\is_string($hash)) {
                throw new \RuntimeException('The stored two-factor recovery codes are invalid.');
            }
        }

        return $hashes;
    }

    /** @return array{first_name: string, middle_name: ?string, last_name: ?string} */
    private static function names(string $firstName, ?string $middleName, ?string $lastName): array
    {
        return [
            'first_name' => self::firstName($firstName),
            'middle_name' => self::namePart($middleName, 'middle_name'),
            'last_name' => self::namePart($lastName, 'last_name'),
        ];
    }

    private static function firstName(?string $value): string
    {
        return self::namePart($value, 'first_name') ?? throw HttpException::badRequest('Send a first_name.');
    }

    private static function namePart(?string $value, string $field): ?string
    {
        $part = \trim($value ?? '');
        if (\mb_strlen($part) > 120) {
            throw HttpException::badRequest($field . ' may contain up to 120 characters.');
        }

        return $part === '' ? null : $part;
    }

    /** @param array<string, mixed> $row */
    private static function displayName(array $row): string
    {
        return \implode(' ', \array_filter([$row['first_name'], $row['middle_name'], $row['last_name']], 'is_string'));
    }

    private function reduceAccess(string $id, bool $suspend): void
    {
        $this->db()->transaction(function (Connection $db) use ($id, $suspend): void {
            $admins = $db->table(self::ROLES)->where('role', self::ADMIN);

            // Serialize removals so concurrent requests cannot both remove
            // an administrator based on the same count.
            $admins->update(['role' => self::ADMIN]);

            $user = $this->user($id);
            $row = $user->first() ?? throw HttpException::notFound();
            $active = self::isActive($row);
            $role = $admins->where('account_id', $id);
            $administrator = $role->exists();
            if ($active && $administrator && $db->table(self::ROLES)
                ->join(self::USERS, self::ROLES . '.account_id', '=', self::USERS . '.id')
                ->where(self::ROLES . '.role', self::ADMIN)->where(self::USERS . '.active', true)->count() <= 1) {
                throw new HttpException(409, 'At least one active administrator must remain.');
            }

            if ($suspend && $active) {
                $user->update(['active' => false, 'session_nonce' => \bin2hex(\random_bytes(16))]);
            } elseif (!$suspend && $role->delete() === 1) {
                $user->update(['session_nonce' => \bin2hex(\random_bytes(16))]);
            }
        }, retries: 2);
    }

    /**
     * @param array{first_name: string, middle_name: ?string, last_name: ?string} $names
     * @return array<string, int|string|null>
     */
    private function newAccount(string $email, array $names, ?Secret $password): array
    {
        return [
            'id' => \bin2hex(\random_bytes(16)), 'email' => $email,
            'password_hash' => $password === null ? '' : $this->password->hash($password),
        ] + $names;
    }

    /** @param array<string, int|string|null> $record */
    private function create(Connection $db, array $record, string $role): Account
    {
        $record['created_at'] = \time();
        if (!UniqueClaim::insert($db, self::USERS, $record)) {
            throw new HttpException(409, 'This email address already has an account.');
        }
        $db->table(self::ROLES)->insert(['account_id' => $record['id'], 'role' => $role, 'created_at' => $record['created_at']]);

        return $this->account($record) ?? throw new \LogicException('The account could not be loaded.');
    }

    /** @param array<string, mixed>|null $row */
    private function account(?array $row): ?Account
    {
        if ($row === null) {
            return null;
        }
        $roles = [];
        $stored = [];
        foreach ($this->db()->table(self::ROLES)->where('account_id', $row['id'])->get() as $assignment) {
            $role = (string) $assignment['role'];
            $roles[] = $role;
            if (($assignment['role_source'] ?? null) === AccountRoles::SOURCE) {
                $stored[] = $role;
            }
        }

        $hash = (string) $row['password_hash'];

        return new Account(new Identity((string) $row['id'], self::displayName($row), $roles, [
            'email' => (string) $row['email'],
            'email_verified' => isset($row['verified_at']),
            'first_name' => $row['first_name'],
            'middle_name' => $row['middle_name'],
            'last_name' => $row['last_name'],
        ], $this->roleDefinitions->grantsFor($stored)), $hash === '' ? null : $hash, self::isActive($row), self::sessionRevision($row));
    }

    /** @param array<string, mixed> $row */
    private static function isActive(array $row): bool
    {
        return \in_array($row['active'] ?? true, [true, 1, '1', 't', 'true'], true);
    }

    /** @param array<string, mixed> $row */
    private static function sessionRevision(array $row): string
    {
        return \hash('sha256', (string) $row['password_hash'] . "\0" . (string) ($row['session_nonce'] ?? ''));
    }

    private function user(string $id): QueryBuilder
    {
        return $this->db()->table(self::USERS)->where('id', $id);
    }

    private function db(): Connection
    {
        return $this->connections->connection();
    }
}
