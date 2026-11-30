<?php

declare(strict_types=1);

namespace App\Modules\Accounts;

use App\Engine\Auth\Account;
use App\Engine\Auth\AtomicRecoveryCodes;
use App\Engine\Auth\EmailVerifiable;
use App\Engine\Auth\Identity;
use App\Engine\Auth\Password;
use App\Engine\Auth\PasswordResettable;
use App\Engine\Auth\TwoFactorAccounts;
use App\Engine\Auth\UserProvider;
use App\Engine\Database\Connection;
use App\Engine\Database\ConnectionManager;
use App\Engine\Database\Query\QueryBuilder;
use App\Engine\Http\HttpException;
use App\Engine\Security\Encrypter;
use App\Engine\Security\Secret;
use App\Engine\Workflow\UniqueClaim;

final class Accounts implements UserProvider, PasswordResettable, EmailVerifiable, TwoFactorAccounts, AtomicRecoveryCodes
{
    public const USERS = 'starter_accounts';
    public const ROLES = 'starter_account_roles';
    public const INVITES = 'starter_account_invites';
    public const ADMIN = 'accounts.admin';
    public const MEMBER = 'accounts.member';

    public function __construct(
        private readonly ConnectionManager $connections,
        private readonly Password $password,
        private readonly Encrypter $encrypter,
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

    public function register(string $email, string $name, Secret $password): Account
    {
        $record = $this->newAccount(self::validEmail($email), $name, $password);

        return $this->db()->transaction(fn(Connection $db): Account => $this->create($db, $record, self::MEMBER));
    }

    public function invite(string $email, bool $bootstrap = false): string
    {
        $email = self::validEmail($email);
        $token = \bin2hex(\random_bytes(32));
        $hash = \hash('sha256', $token);
        $invite = ['token_hash' => $hash, 'email' => $email, 'expires_at' => \time() + 86400];
        $db = $this->db();
        if (!$bootstrap) {
            $db->table(self::INVITES)->insert(['id' => $hash, 'role' => self::MEMBER] + $invite);

            return $token;
        }
        if (!UniqueClaim::insert($db, self::INVITES, ['id' => 'initial-admin', 'role' => self::ADMIN] + $invite)
            && $db->table(self::INVITES)->where('id', 'initial-admin')->whereNull('used_at')
                ->where('expires_at', '<=', \time())->update($invite) !== 1) {
            throw new \DomainException('An initial administrator invitation is already active or was redeemed.');
        }

        return $token;
    }

    public function accept(#[\SensitiveParameter] string $token, string $name, Secret $password): Account
    {
        $hash = \hash('sha256', $token);
        $db = $this->db();
        $entry = $db->table(self::INVITES)->where('token_hash', $hash)->whereNull('used_at');
        $invitation = $entry->where('expires_at', '>', \time())->first();
        if ($invitation === null) {
            throw HttpException::notFound();
        }
        $record = $this->newAccount((string) $invitation['email'], $name, $password);

        return $db->transaction(function (Connection $db) use ($entry, $record, $invitation): Account {
            $now = \time();
            if ($entry->where('expires_at', '>', $now)->update(['used_at' => $now]) !== 1) {
                throw HttpException::notFound();
            }

            return $this->create($db, $record + ['verified_at' => $now], (string) $invitation['role']);
        });
    }

    public function profile(Account $account, string $name): void
    {
        $this->user($account->identity->id)->update(['name' => self::validName($name)]);
    }

    public function promote(string $id): void
    {
        if ($this->byId($id) === null) {
            throw HttpException::notFound();
        }
        UniqueClaim::insert($this->db(), self::ROLES, ['account_id' => $id, 'role' => self::ADMIN]);
    }

    /** @return list<array<string, mixed>> */
    public function listing(int $offset): array
    {
        return $this->db()->table(self::USERS)->select('id', 'email', 'name', 'verified_at')->orderBy('id')->limit(100)->offset($offset)->get();
    }

    public function emailFor(Account $account): ?string
    {
        $email = $account->identity->attribute('email');

        return \is_string($email) ? $email : null;
    }

    public function resetPassword(Account $account, string $passwordHash): void
    {
        if ($this->user($account->identity->id)->where('password_hash', $account->passwordHash)->update(['password_hash' => $passwordHash]) !== 1) {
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

    private static function validName(string $name): string
    {
        $name = \trim($name);
        if ($name === '' || \mb_strlen($name) > 120) {
            throw HttpException::badRequest('Send a name of up to 120 characters.');
        }

        return $name;
    }

    /** @return array<string, int|string> */
    private function newAccount(string $email, string $name, Secret $password): array
    {
        return [
            'id' => \bin2hex(\random_bytes(16)), 'email' => $email, 'name' => self::validName($name),
            'password_hash' => $this->password->hash($password),
        ];
    }

    /** @param array<string, int|string> $record */
    private function create(Connection $db, array $record, string $role): Account
    {
        if (!UniqueClaim::insert($db, self::USERS, $record)) {
            throw new HttpException(409, 'This email address already has an account.');
        }
        $db->table(self::ROLES)->insert(['account_id' => $record['id'], 'role' => $role]);

        return $this->account($record) ?? throw new \LogicException('The account could not be loaded.');
    }

    /** @param array<string, mixed>|null $row */
    private function account(?array $row): ?Account
    {
        if ($row === null) {
            return null;
        }
        $roles = [];
        foreach ($this->db()->table(self::ROLES)->where('account_id', $row['id'])->get() as $role) {
            $roles[] = (string) $role['role'];
        }

        return new Account(new Identity((string) $row['id'], (string) $row['name'], $roles, [
            'email' => (string) $row['email'],
            'email_verified' => isset($row['verified_at']),
        ]), (string) $row['password_hash']);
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
