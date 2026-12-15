<?php

declare(strict_types=1);

namespace App\Engine\Workspaces;

use App\Engine\Auth\Authorizer;
use App\Engine\Auth\Identity;
use App\Engine\Auth\TenantContext;
use App\Engine\Auth\TenantScope;
use App\Engine\Auth\UserProvider;
use App\Engine\Config\Config;
use App\Engine\Database\Connection;
use App\Engine\Database\ConnectionManager;
use App\Engine\Database\Query\QueryBuilder;
use App\Engine\Http\HttpException;
use App\Engine\Transfers\WorkspaceAccess;
use App\Engine\Workflow\AuditHistory;
use App\Engine\Workflow\UniqueClaim;

final class Workspaces implements WorkspaceAccess
{
    public const WORKSPACES = 'starter_workspaces';
    public const MEMBERS = 'starter_workspace_members';
    public const INVITES = 'starter_workspace_invites';
    public const RECORDS = 'starter_workspace_records';
    public const OWNER = 'workspace.owner';
    public const EDITOR = 'workspace.editor';
    public const VIEWER = 'workspace.viewer';

    public function __construct(
        private readonly ConnectionManager $connections,
        private readonly Authorizer $access,
        private readonly TenantContext $context,
        private readonly Config $config,
        private readonly AuditHistory $audit,
    ) {}

    public function create(Identity $actor, string $name): string
    {
        $name = \trim($name);
        if ($actor->isGuest()) {
            throw HttpException::unauthorized();
        }
        if ($name === '' || \mb_strlen($name) > 120 || \strlen($actor->id) > 191) {
            throw HttpException::badRequest('Send a workspace name of up to 120 characters and use an account with a valid ID.');
        }
        $id = \bin2hex(\random_bytes(16));
        $this->db()->transaction(static function (Connection $db) use ($id, $name, $actor): void {
            $db->table(self::WORKSPACES)->insert(['id' => $id, 'name' => $name]);
            $db->table(self::MEMBERS)->insert(self::memberRow($id, $actor->id, self::OWNER));
        });

        return $id;
    }

    /** @return list<array<string, mixed>> */
    public function listing(Identity $actor, int $offset = 0): array
    {
        return $this->db()->table(self::MEMBERS)->join(self::WORKSPACES, self::MEMBERS . '.workspace_id', '=', self::WORKSPACES . '.id')
            ->where(self::MEMBERS . '.user_key', \hash('sha256', $actor->id))->select(self::WORKSPACES . '.id', self::WORKSPACES . '.name', self::MEMBERS . '.role')
            ->orderBy(self::WORKSPACES . '.id')->limit(100)->offset($offset)->get();
    }

    /**
     * @template T
     * @param \Closure(TenantScope): T $operation
     * @return T
     */
    public function within(Identity $actor, string $id, string $capability, \Closure $operation): mixed
    {
        if ($actor->isGuest() || \preg_match('/\A[0-9a-f]{32}\z/', $id) !== 1) {
            throw HttpException::notFound();
        }
        $role = $this->membership($id, $actor->id)->first()['role'] ?? null;
        if ($role !== self::OWNER && $role !== self::EDITOR && $role !== self::VIEWER) {
            throw HttpException::notFound();
        }
        $scope = new TenantScope($id, $actor, $role);
        $scope->authorize($this->access, $capability);

        return $this->context->run($scope, $operation);
    }

    /**
     * Re-resolve the user and membership when processing previously queued work.
     *
     * @template T
     * @param \Closure(TenantScope): T $operation
     * @return T
     */
    public function forJob(UserProvider $users, string $userId, string $id, string $capability, \Closure $operation): mixed
    {
        $account = $users->byId($userId);
        if ($account === null || !$account->active) {
            throw HttpException::notFound();
        }

        return $this->within($account->identity, $id, $capability, $operation);
    }

    public function invite(TenantScope $scope, string $email, string $role): string
    {
        $scope->authorize($this->access, 'workspace.members');
        $role = self::invitableRole($role);
        $email = \mb_strtolower(\trim($email));
        if (\strlen($email) > 254 || !\filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            throw HttpException::badRequest('Send a valid email address.');
        }
        $token = \bin2hex(\random_bytes(32));
        $this->db()->table(self::INVITES)->insert($scope->row([
            'id' => \hash('sha256', $token), 'email' => $email, 'role' => $role, 'expires_at' => \time() + 86400,
        ]));

        return $token;
    }

    public function accept(Identity $actor, #[\SensitiveParameter] string $token): string
    {
        $email = $actor->attribute('email');
        if (!\is_string($email) || $actor->attribute('email_verified') !== true || \strlen($actor->id) > 191) {
            throw HttpException::forbidden('Verify your account email before accepting a workspace invitation.');
        }
        $db = $this->db();
        $invites = $db->table(self::INVITES)->where('id', \hash('sha256', $token))->where('email', \mb_strtolower(\trim($email)))
            ->whereNull('used_at')->where('expires_at', '>', \time());
        $invite = $invites->first();
        if ($invite === null) {
            throw HttpException::notFound();
        }
        $id = (string) $invite['workspace_id'];
        $role = self::invitableRole((string) $invite['role']);
        $db->transaction(static function (Connection $db) use ($invites, $id, $role, $actor): void {
            if ($invites->where('expires_at', '>', \time())->update(['used_at' => \time()]) !== 1) {
                throw HttpException::notFound();
            }
            UniqueClaim::insert($db, self::MEMBERS, self::memberRow($id, $actor->id, $role));
        });

        return $id;
    }

    /** @return list<array<string, mixed>> */
    public function members(TenantScope $scope, int $offset): array
    {
        $scope->authorize($this->access, 'workspace.members');

        return $scope->table($this->db(), self::MEMBERS)->select('user_id', 'role')->orderBy('user_id')->limit(100)->offset($offset)->get();
    }

    public function changeRole(TenantScope $scope, string $user, string $role): void
    {
        $scope->authorize($this->access, 'workspace.members');
        $query = $this->editableMembership($scope, $user);
        $query->update(['role' => self::invitableRole($role)]);
    }

    public function remove(TenantScope $scope, string $user): void
    {
        $scope->authorize($this->access, 'workspace.members');
        $this->editableMembership($scope, $user)->delete();
    }

    /** Save a record using the surrounding request or CSV row transaction. */
    public function saveRecord(Connection $db, TenantScope $scope, string $id, string $value, string $action): bool
    {
        $scope->authorize($this->access, 'workspace.write');
        $record = $scope->table($db, self::RECORDS)->where('id', $id);
        $created = UniqueClaim::insert($db, self::RECORDS, $scope->row(['id' => $id, 'value' => $value]));
        $before = $created ? [] : ($record->lockForUpdate()->first() ?? []);
        if (!$created) {
            $record->update(['value' => $value]);
        }
        if ($this->config->bool('workflows.enabled')) {
            $actor = $scope->actor->id;
            $this->audit->record(
                $db,
                \mb_strlen($actor) > 150 ? \hash('sha256', $actor) : $actor,
                $action,
                self::RECORDS,
                $scope->auditId($id),
                $created ? [] : ['value' => $before['value'] ?? null],
                ['value' => $value],
            );
        }

        return $created;
    }

    public function db(): Connection
    {
        return $this->connections->connection();
    }

    private function editableMembership(TenantScope $scope, string $user): QueryBuilder
    {
        $query = $this->membership($scope->id, $user)->where('role', '<>', self::OWNER);
        if (!$query->exists()) {
            throw HttpException::notFound();
        }

        return $query;
    }

    private function membership(string $id, string $user): QueryBuilder
    {
        return $this->db()->table(self::MEMBERS)->where('workspace_id', $id)->where('user_key', \hash('sha256', $user));
    }

    /** @return array<string, string> */
    private static function memberRow(string $id, string $user, string $role): array
    {
        return ['workspace_id' => $id, 'user_id' => $user, 'user_key' => \hash('sha256', $user), 'role' => $role];
    }

    private static function invitableRole(string $role): string
    {
        return match ($role) {
            self::EDITOR, self::VIEWER => $role,
            default => throw HttpException::badRequest('The role must be workspace.editor or workspace.viewer.'),
        };
    }
}
