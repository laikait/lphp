<?php

declare(strict_types=1);

namespace App\Engine\Transfers;

use App\Engine\Auth\Identity;
use App\Engine\Auth\TenantScope;
use App\Engine\Auth\UserProvider;
use App\Engine\Config\Config;
use App\Engine\Container\Container;
use App\Engine\Database\Connection;
use App\Engine\Database\ConnectionManager;
use App\Engine\Database\Query\QueryBuilder;
use App\Engine\Hook\HookEngine;
use App\Engine\Http\HttpException;
use App\Engine\Http\StreamResponse;
use App\Engine\Outbox\Outbox;
use App\Engine\Storage\Storage;
use App\Engine\Workflow\CsvImport;
use App\Engine\Workflow\CsvImports;

final class Transfers
{
    public const TABLE = 'starter_transfers';
    public const MAX_BYTES = 104857600;

    public function __construct(
        private readonly ConnectionManager $connections,
        private readonly Container $container,
        private readonly Config $config,
        private readonly TransferAccess $access,
        private readonly UserProvider $users,
        private readonly Storage $storage,
        private readonly Outbox $outbox,
        private readonly CsvImports $imports,
        private readonly HookEngine $hooks,
    ) {}

    /** @return array{imports: list<string>, exports: list<string>} */
    public function catalog(Identity $actor, ?string $workspace): array
    {
        return $this->access->within($actor, $workspace, fn(?TenantScope $scope): array => [
            'imports' => \array_keys($this->definitions('imports', $scope, CsvImport::class)),
            'exports' => \array_keys($this->definitions('exports', $scope, CsvExport::class)),
        ]);
    }

    /** @return list<array<string, mixed>> */
    public function listing(Identity $actor, ?string $workspace, int $offset): array
    {
        return $this->access->within($actor, $workspace, function () use ($actor, $workspace, $offset): array {
            $query = $this->db()->table(self::TABLE)->where('owner_key', self::ownerKey($actor));
            $query = $workspace === null ? $query->whereNull('workspace_id') : $query->where('workspace_id', $workspace);

            return \array_map($this->summary(...), $query->orderByDesc('created_at')->orderByDesc('id')->limit(100)->offset($offset)->get());
        });
    }

    /** @param resource $source */
    public function startImport(Identity $actor, ?string $workspace, string $type, mixed $source): string
    {
        return $this->access->within($actor, $workspace, function (?TenantScope $scope) use ($actor, $type, $source): string {
            $handler = $this->definitions('imports', $scope, CsvImport::class)[$type] ?? throw HttpException::notFound();
            $row = $this->newRecord($actor, $scope, 'import', $type);
            $id = $row['id'];
            $path = self::path($scope, $id, 'input.csv');
            $disk = $this->storage->disk($row['disk']);
            $upload = $this->record($id)->where('state', 'uploading');
            $this->db()->table(self::TABLE)->insert(['state' => 'uploading', 'path' => $path] + $row);
            try {
                $disk->put($path, $source);
                $this->db()->transaction(function (Connection $db) use ($row, $id, $path, $handler, $upload): void {
                    $import = $this->imports->start(
                        $db,
                        $row['disk'],
                        $path,
                        $handler,
                        $this->queue(),
                        static fn(): RunTransfer => new RunTransfer($id),
                    );
                    if ($upload->where('expires_at', '>', \time())->update(['state' => 'queued', 'import_id' => $import]) !== 1) {
                        throw new \RuntimeException('The transfer expired during upload.');
                    }
                });
            } catch (\Throwable $failure) {
                $upload->update(['expires_at' => \time(), 'last_error' => $failure::class]);
                throw $failure;
            }

            return $id;
        });
    }

    public function startExport(Identity $actor, ?string $workspace, string $type): string
    {
        return $this->access->within($actor, $workspace, function (?TenantScope $scope) use ($actor, $type): string {
            if (!isset($this->definitions('exports', $scope, CsvExport::class)[$type])) {
                throw HttpException::notFound();
            }
            $row = $this->newRecord($actor, $scope, 'export', $type);
            $id = $row['id'];
            $this->db()->transaction(function (Connection $db) use ($row, $id): void {
                $db->table(self::TABLE)->insert($row);
                $this->outbox->record($db, new RunTransfer($id), $this->queue());
            });

            return $id;
        }, readWorkspace: true);
    }

    /** @return array<string, mixed> */
    public function status(Identity $actor, string $id): array
    {
        $row = $this->owned($actor, $id);

        return $this->access->within($actor, self::workspace($row), function () use ($row): array {
            $status = $this->summary($row);
            if (\is_string($row['import_id']) && $status['state'] !== 'expired') {
                $status['progress'] = $this->imports->status($this->db(), $row['import_id']);
            }

            return $status;
        });
    }

    public function download(Identity $actor, string $id, bool $report): StreamResponse
    {
        $row = $this->owned($actor, $id);

        return $this->access->within($actor, self::workspace($row), function () use ($row, $report): StreamResponse {
            if ($row['state'] !== 'ready' || (int) $row['expires_at'] <= \time()) {
                throw HttpException::notFound();
            }
            if ($report && \is_string($row['import_id'])) {
                return $this->imports->report($this->db(), $row['import_id']);
            }
            if ($report || $row['kind'] !== 'export' || !\is_string($row['path'])) {
                throw HttpException::notFound();
            }
            $disk = $this->storage->disk((string) $row['disk']);
            $path = $row['path'];

            return new StreamResponse(static function () use ($disk, $path): void {
                $stream = $disk->readStream($path);
                try {
                    \fpassthru($stream);
                } finally {
                    \fclose($stream);
                }
            }, headers: [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="export.csv"',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }, readWorkspace: !$report && $row['kind'] === 'export');
    }

    public function process(string $id): void
    {
        $pending = $this->record($id)->where('state', 'queued')->where('expires_at', '>', \time());
        $row = $pending->first();
        if ($row === null) {
            return;
        }
        $account = $this->users->byId((string) $row['owner']);
        if ($account === null || !$account->active || self::ownerKey($account->identity) !== $row['owner_key']) {
            $pending->update(['state' => 'blocked']);

            return;
        }
        try {
            $this->access->within($account->identity, self::workspace($row), function (?TenantScope $scope) use ($account, $row, $pending): void {
                if (\is_string($row['import_id'])) {
                    $handler = $this->definitions('imports', $scope, CsvImport::class)[(string) $row['type']] ?? null;
                    $saved = $this->db()->table(CsvImports::TABLE)->where('id', $row['import_id'])->first()['handler'] ?? null;
                    if ($handler === null || !\is_string($saved) || !self::sameImportHandler($handler, $saved)) {
                        throw HttpException::notFound();
                    }
                    $this->imports->process($this->db(), $row['import_id']);
                    $this->markReady($pending);
                } else {
                    $this->export($account->identity, $scope, $row, $pending);
                }
            }, readWorkspace: $row['kind'] === 'export');
        } catch (HttpException $failure) {
            if (!\in_array($failure->status(), [401, 403, 404], true)) {
                throw $failure;
            }
            $pending->update(['state' => 'blocked']);
        } catch (\Throwable $failure) {
            $pending->update(['last_error' => $failure::class]);
            throw $failure;
        }
    }

    /** @param class-string<CsvImport> $handler */
    private static function sameImportHandler(string $handler, string $saved): bool
    {
        // A queued import may still name the pre-upgrade class alias.
        return $handler === $saved || (\class_exists($saved)
            && (new \ReflectionClass($saved))->getName() === (new \ReflectionClass($handler))->getName());
    }

    public function prune(int $limit = 100): int
    {
        $now = \time();
        $db = $this->db();
        $expired = $db->table(self::TABLE)->where('expires_at', '<=', $now)->whereNull('cleaned_at');
        $count = 0;
        foreach ($expired->orderBy('expires_at')->limit(\max(1, \min(1000, $limit)))->get() as $row) {
            $entry = $expired->where('id', $row['id']);
            // Re-read after making the record unavailable so a worker cannot
            // publish a file after cleanup has inspected its path.
            $entry->update(['state' => 'expired']);
            $current = $entry->first();
            if ($current === null) {
                continue;
            }
            $disk = $this->storage->disk((string) $current['disk']);
            foreach ($disk->files(self::directory(self::workspace($current), (string) $current['id'])) as $path) {
                $disk->delete($path);
            }
            $count += $db->transaction(static function (Connection $db) use ($current, $now, $entry): int {
                if (\is_string($current['import_id'])) {
                    $db->table(CsvImports::REJECTIONS)->where('import_id', $current['import_id'])->delete();
                    $db->table(CsvImports::TABLE)->where('id', $current['import_id'])->delete();
                }

                return $entry->update(['path' => null, 'import_id' => null, 'cleaned_at' => $now]);
            });
        }

        return $count;
    }

    /** @param array<string, mixed> $row */
    private function export(Identity $actor, ?TenantScope $scope, array $row, QueryBuilder $pending): void
    {
        $type = (string) $row['type'];
        $class = $this->definitions('exports', $scope, CsvExport::class)[$type] ?? throw HttpException::notFound();
        $handler = $this->container->get($class);
        $path = self::path($scope, (string) $row['id'], 'export-' . \bin2hex(\random_bytes(16)) . '.csv');
        $disk = $this->storage->disk((string) $row['disk']);
        $buffer = \fopen('php://temp', 'w+b');
        if ($buffer === false) {
            throw new \RuntimeException('The export could not open a temporary stream.');
        }
        try {
            $bytes = 0;
            foreach ($handler->rows($this->db(), $actor, $scope) as $cells) {
                $written = \fputcsv($buffer, \array_map(self::csvCell(...), $cells), escape: '');
                if ($written === false || ($bytes += $written) > self::MAX_BYTES) {
                    throw new \RuntimeException('The export could not be written or exceeded 100 MiB.');
                }
            }
            \rewind($buffer);
            if (!$pending->where('expires_at', '>', \time())->exists()) {
                return;
            }
            $disk->put($path, $buffer);
        } finally {
            \fclose($buffer);
        }
        try {
            $this->db()->transaction(function () use ($pending, $path, $actor, $row): void {
                if ($this->markReady($pending, $path)) {
                    $this->hooks->do('transfers.export.ready', $actor->id, (string) $row['id']);
                }
            });
        } finally {
            // On retries each attempt owns a different temporary object.
            if (!$this->record((string) $row['id'])->where('path', $path)->exists()) {
                $disk->delete($path);
            }
        }
    }

    private function markReady(QueryBuilder $pending, ?string $path = null): bool
    {
        $now = \time();
        $fields = ['state' => 'ready', 'last_error' => null, 'expires_at' => $now + $this->downloadTtl()];
        return $pending->where('expires_at', '>', $now)->update($path === null ? $fields : $fields + ['path' => $path]) === 1;
    }

    /**
     * @template T of object
     * @param class-string<T> $interface
     * @return array<string, class-string<T>>
     */
    private function definitions(string $kind, ?TenantScope $scope, string $interface): array
    {
        $configured = $this->config->get('Transfers.' . $kind);
        if (!\is_array($configured)) {
            return [];
        }
        $definitions = [];
        foreach ($configured as $type => $definition) {
            if (!\is_string($type) || \preg_match('/\A[a-z0-9][a-z0-9_-]{0,63}\z/', $type) !== 1 || !\is_array($definition)
                || ($definition['scope'] ?? null) !== ($scope === null ? 'account' : 'workspace')) {
                continue;
            }
            $class = $definition['handler'] ?? null;
            if (!\is_string($class) || !\is_a($class, $interface, true)) {
                throw new \LogicException(\sprintf('Transfers.%s.%s must configure a handler implementing %s.', $kind, $type, $interface));
            }
            $definitions[$type] = $class;
        }

        return $definitions;
    }

    /** @return array{id: string, owner: string, owner_key: string, workspace_id: ?string, kind: string, type: string, state: string, disk: string, created_at: int, expires_at: int} */
    private function newRecord(Identity $actor, ?TenantScope $scope, string $kind, string $type): array
    {
        $now = \time();

        return [
            'id' => \bin2hex(\random_bytes(16)), 'owner' => $actor->id, 'owner_key' => self::ownerKey($actor),
            'workspace_id' => $scope?->id, 'kind' => $kind, 'type' => $type, 'state' => 'queued',
            'disk' => $this->config->string('Transfers.disk', 'local') ?? 'local',
            'created_at' => $now, 'expires_at' => $now + \max(60, \min(2592000, $this->config->int('Transfers.pending_ttl') ?? 604800)),
        ];
    }

    /** @return array<string, mixed> */
    private function owned(Identity $actor, string $id): array
    {
        if ($actor->isGuest() || \preg_match('/\A[0-9a-f]{32}\z/', $id) !== 1) {
            throw HttpException::notFound();
        }

        return $this->record($id)->where('owner_key', self::ownerKey($actor))->first() ?? throw HttpException::notFound();
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function summary(array $row): array
    {
        return [
            'id' => $row['id'], 'workspace' => self::workspace($row), 'kind' => $row['kind'], 'type' => $row['type'],
            'state' => (int) $row['expires_at'] <= \time() ? 'expired' : $row['state'],
            'created_at' => (int) $row['created_at'], 'expires_at' => (int) $row['expires_at'],
            'last_error' => $row['last_error'],
        ];
    }

    private function record(string $id): QueryBuilder
    {
        return $this->db()->table(self::TABLE)->where('id', $id);
    }

    private function db(): Connection
    {
        return $this->connections->connection();
    }

    private function queue(): ?string
    {
        return $this->config->string('Transfers.queue') ?: null;
    }

    private function downloadTtl(): int
    {
        return \max(60, \min(2592000, $this->config->int('Transfers.download_ttl') ?? 86400));
    }

    /** @param array<string, mixed> $row */
    private static function workspace(array $row): ?string
    {
        return \is_string($row['workspace_id']) ? $row['workspace_id'] : null;
    }

    private static function ownerKey(Identity $actor): string
    {
        return \hash('sha256', $actor->id);
    }

    private static function path(?TenantScope $scope, string $id, string $filename): string
    {
        return self::directory($scope?->id, $id) . '/' . $filename;
    }

    private static function directory(?string $workspace, string $id): string
    {
        return ($workspace === null ? '' : 'workspaces/' . $workspace . '/') . 'transfers/' . $id;
    }

    private static function csvCell(string|int|float|null $cell): string
    {
        if (\is_string($cell) && \preg_match('/\A(?:[\x00-\x20]*[=+\-@]|[\t\r\n])/u', $cell) === 1) {
            return "'" . $cell;
        }

        return (string) $cell;
    }
}
