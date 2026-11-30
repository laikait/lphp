<?php

declare(strict_types=1);

namespace App\Modules\Workspaces;

use App\Engine\Auth\Identity;
use App\Engine\Auth\TenantScope;
use App\Engine\Config\Config;
use App\Engine\Database\Connection;
use App\Engine\Http\HttpException;
use App\Engine\Http\JsonResponse;
use App\Engine\Http\Request;
use App\Engine\Http\Response;
use App\Engine\Session\Session;
use App\Engine\Workflow\AuditHistory;
use App\Engine\Workflow\Idempotency;

final class WorkspaceEndpoints
{
    public function __construct(
        private readonly Workspaces $workspaces,
        private readonly Config $config,
        private readonly AuditHistory $auditHistory,
        private readonly Idempotency $idempotency,
    ) {}

    public function listing(Identity $identity, Request $request): JsonResponse
    {
        return $this->reply(['workspaces' => $this->workspaces->listing($identity, $this->offset($request))]);
    }

    public function create(Identity $identity, Request $request): JsonResponse
    {
        return $this->reply(['id' => $this->workspaces->create($identity, $this->field($request, 'name'))], 201);
    }

    public function current(Identity $identity, Session $session): JsonResponse
    {
        $id = $session->get('workspaces.current');
        if (!\is_string($id)) {
            throw HttpException::notFound();
        }

        return $this->show($identity, $id);
    }

    public function show(Identity $identity, string $workspace): JsonResponse
    {
        return $this->workspaces->within($identity, $workspace, 'workspace.read', function (TenantScope $scope): JsonResponse {
            $row = $this->workspaces->db()->table(Workspaces::WORKSPACES)->where('id', $scope->id)->first();

            return $this->reply(['id' => $scope->id, 'name' => $row['name'] ?? null, 'role' => $scope->role]);
        });
    }

    public function switch(Identity $identity, string $workspace, Session $session): JsonResponse
    {
        $response = $this->show($identity, $workspace);
        $session->set('workspaces.current', $workspace);

        return $response;
    }

    public function invite(Identity $identity, string $workspace, Request $request): JsonResponse
    {
        return $this->workspaces->within($identity, $workspace, 'workspace.members', fn(TenantScope $scope): JsonResponse =>
            $this->reply(['token' => $this->workspaces->invite($scope, $this->field($request, 'email'), $this->field($request, 'role'))], 201));
    }

    public function accept(Identity $identity, Request $request): JsonResponse
    {
        return $this->reply(['id' => $this->workspaces->accept($identity, $this->field($request, 'token'))]);
    }

    public function members(Identity $identity, string $workspace, Request $request): JsonResponse
    {
        return $this->workspaces->within($identity, $workspace, 'workspace.members', fn(TenantScope $scope): JsonResponse =>
            $this->reply(['members' => $this->workspaces->members($scope, $this->offset($request))]));
    }

    public function changeRole(Identity $identity, string $workspace, string $user, Request $request): JsonResponse
    {
        return $this->workspaces->within($identity, $workspace, 'workspace.members', function (TenantScope $scope) use ($user, $request): JsonResponse {
            $this->workspaces->changeRole($scope, $user, $this->field($request, 'role'));

            return $this->reply(['changed' => true]);
        });
    }

    public function remove(Identity $identity, string $workspace, string $user): JsonResponse
    {
        return $this->workspaces->within($identity, $workspace, 'workspace.members', function (TenantScope $scope) use ($user): JsonResponse {
            $this->workspaces->remove($scope, $user);

            return $this->reply(['removed' => true]);
        });
    }

    public function record(Identity $identity, string $workspace, string $record): JsonResponse
    {
        $record = $this->recordId($record);

        return $this->workspaces->within($identity, $workspace, 'workspace.read', function (TenantScope $scope) use ($record): JsonResponse {
            $row = $scope->table($this->workspaces->db(), Workspaces::RECORDS)->where('id', $record)->first();
            if ($row === null) {
                throw HttpException::notFound();
            }

            return $this->reply(['id' => $record, 'value' => $row['value']]);
        });
    }

    public function save(Identity $identity, string $workspace, string $record, Request $request): Response
    {
        $record = $this->recordId($record);
        $value = $this->field($request, 'value');
        $db = $this->workspaces->db();

        return $this->workspaces->within($identity, $workspace, 'workspace.write', function (TenantScope $scope) use ($db, $record, $value, $request): Response {
            $workflow = $this->config->bool('workflows.enabled');
            $write = function (Connection $db) use ($scope, $record, $value): JsonResponse {
                $created = $this->workspaces->saveRecord($db, $scope, $record, $value, 'workspace.record.save');

                return $this->reply(['id' => $record, 'value' => $value], $created ? 201 : 200);
            };
            if ($workflow && $request->hasHeader('Idempotency-Key')) {
                return $this->idempotency->run($db, $request, $scope->idempotencyScope('record.save'), $write)
                    ->withHeader('Cache-Control', 'no-store');
            }

            return $db->transaction($write);
        });
    }

    public function audit(Identity $identity, string $workspace, string $record): JsonResponse
    {
        if (!$this->config->bool('workflows.enabled')) {
            throw HttpException::notFound();
        }
        $record = $this->recordId($record);

        return $this->workspaces->within($identity, $workspace, 'workspace.members', fn(TenantScope $scope): JsonResponse =>
            $this->reply(['audit' => $this->auditHistory->forEntity($this->workspaces->db(), Workspaces::RECORDS, $scope->auditId($record))]));
    }

    private function recordId(string $id): string
    {
        if (\preg_match('/\A[a-z0-9][a-z0-9_-]{0,63}\z/', $id) !== 1) {
            throw HttpException::notFound();
        }

        return $id;
    }

    private function field(Request $request, string $key): string
    {
        $value = $request->input($key);
        if (!\is_string($value) || $value === '' || \strlen($value) > 4096) {
            throw HttpException::badRequest('Missing or invalid ' . $key . '.');
        }

        return $value;
    }

    private function offset(Request $request): int
    {
        return \max(0, (int) \filter_var($request->query('offset', '0'), \FILTER_VALIDATE_INT));
    }

    /** @param array<string, mixed> $body */
    private function reply(array $body, int $status = 200): JsonResponse
    {
        return new JsonResponse($body, $status, ['Cache-Control' => 'no-store']);
    }
}
