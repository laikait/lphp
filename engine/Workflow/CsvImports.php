<?php

declare(strict_types=1);

namespace App\Engine\Workflow;

use App\Engine\Container\Container;
use App\Engine\Database\Connection;
use App\Engine\Error\FrameworkException;
use App\Engine\Http\HttpException;
use App\Engine\Http\StreamResponse;
use App\Engine\Outbox\Outbox;
use App\Engine\Storage\Storage;

final class CsvImports
{
    public const TABLE = 'csv_imports';

    public const REJECTIONS = 'csv_import_rejections';

    private const MAX_BYTES = 104857600;

    public function __construct(
        private readonly Storage $storage,
        private readonly Outbox $outbox,
        private readonly Container $container,
    ) {}

    /**
     * @param class-string<CsvImport> $handler
     * @param (\Closure(string, string): \App\Engine\Queue\Job)|null $job Builds a job from the connection name and import ID.
     */
    public function start(Connection $db, string $disk, string $path, string $handler, ?string $queue = null, ?\Closure $job = null): string
    {
        if (!\is_a($handler, CsvImport::class, true)) {
            throw new \InvalidArgumentException('The CSV handler must implement CsvImport.');
        }

        $source = $this->storage->disk($disk);

        if (!$source->exists($path) || $source->size($path) > self::MAX_BYTES) {
            throw new FrameworkException('The CSV source is missing or exceeds 100 MiB.');
        }

        $id = \bin2hex(\random_bytes(16));
        $db->transaction(function (Connection $db) use ($id, $disk, $path, $handler, $queue, $job): void {
            $db->table(self::TABLE)->insert([
                'id' => $id,
                'disk' => $disk,
                'path' => $path,
                'handler' => $handler,
                'created_at' => \time(),
            ]);
            $this->outbox->record($db, $job === null ? new RunCsvImport($db->name(), $id) : $job($db->name(), $id), $queue);
        });

        return $id;
    }

    /** @return array{processed: int, accepted: int, rejected: int, completed_at: ?int, last_error: ?string}|null */
    public function status(Connection $db, string $id): ?array
    {
        $row = $db->table(self::TABLE)->where('id', $id)->first();

        return $row === null ? null : [
            'processed' => (int) $row['processed'],
            'accepted' => (int) $row['accepted'],
            'rejected' => (int) $row['rejected'],
            'completed_at' => $row['completed_at'] === null ? null : (int) $row['completed_at'],
            'last_error' => \is_string($row['last_error'] ?? null) ? $row['last_error'] : null,
        ];
    }

    public function report(Connection $db, string $id): StreamResponse
    {
        if ($this->status($db, $id) === null) {
            throw HttpException::notFound();
        }

        return new StreamResponse(function () use ($db, $id): void {
            $output = \fopen('php://output', 'wb');

            if ($output === false) {
                throw new FrameworkException('Could not open the CSV report output.');
            }

            try {
                $this->writeReport($db, $id, $output);
            } finally {
                \fclose($output);
            }
        }, headers: [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="csv-rejections.csv"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** @param resource $output */
    public function writeReport(Connection $db, string $id, mixed $output): void
    {
        self::csv($output, ['row', 'errors']);

        foreach ($db->table(self::REJECTIONS)->where('import_id', $id)->orderBy('row_number')->cursor() as $row) {
            $error = (string) $row['errors'];

            if (\preg_match('/^[\x00-\x20]*[=+\-@]/', $error) === 1 || \str_starts_with($error, "\t") || \str_starts_with($error, "\r")) {
                $error = "'" . $error;
            }

            self::csv($output, [(string) $row['row_number'], $error]);
        }
    }

    /** @internal Called by the worker. */
    public function process(Connection $db, string $id): void
    {
        $import = $db->table(self::TABLE)->where('id', $id);
        $row = $import->first();

        if ($row === null || $row['completed_at'] !== null) {
            return;
        }

        try {
            $input = $this->snapshot((string) $row['disk'], (string) $row['path']);

            try {
                $hash = \hash_init('sha256');
                \hash_update_stream($hash, $input);
                $fingerprint = \hash_final($hash);
                \rewind($input);

                $import->whereNull('source_hash')->update(['source_hash' => $fingerprint]);
                $current = $import->first();

                if ($current === null || $current['source_hash'] !== $fingerprint) {
                    throw new FrameworkException('The CSV source changed after the import began.');
                }

                $this->read($db, $id, $input, (string) $current['handler'], (int) $current['processed']);
                $import->whereNull('completed_at')->update(['completed_at' => \time(), 'last_error' => null]);
            } finally {
                \fclose($input);
            }
        } catch (\Throwable $failure) {
            $import->whereNull('completed_at')->update(['last_error' => $failure::class]);

            throw $failure;
        }
    }

    /** @return resource */
    private function snapshot(string $disk, string $path): mixed
    {
        $source = $this->storage->disk($disk)->readStream($path);
        $copy = \tmpfile();

        try {
            if ($copy === false) {
                throw new FrameworkException('Could not create a temporary stream for the CSV import.');
            }

            $bytes = \stream_copy_to_stream($source, $copy, self::MAX_BYTES + 1);

            if ($bytes === false || $bytes > self::MAX_BYTES || !\rewind($copy)) {
                throw new FrameworkException('The CSV source could not be read or exceeds 100 MiB.');
            }

            return $copy;
        } catch (\Throwable $failure) {
            if (\is_resource($copy)) {
                \fclose($copy);
            }

            throw $failure;
        } finally {
            \fclose($source);
        }
    }

    /** @param resource $input */
    private function read(Connection $db, string $id, mixed $input, string $handlerClass, int $processed): void
    {
        $header = \fgetcsv($input, escape: '');

        if ($header === false || $header === [null]) {
            throw new FrameworkException('The CSV needs a header row.');
        }

        $header[0] = \preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]) ?? '';
        $columns = \array_map(static fn(?string $name): string => \trim($name ?? ''), $header);

        if (!\mb_check_encoding($columns, 'UTF-8') || \in_array('', $columns, true) || \count(\array_unique($columns)) !== \count($columns)) {
            throw new FrameworkException('CSV column names must be valid UTF-8, nonempty and unique.');
        }

        $handler = $this->container->get($handlerClass);

        if (!$handler instanceof CsvImport) {
            throw new FrameworkException('The CSV handler no longer implements CsvImport.');
        }

        $schema = $handler->schema();
        $position = 0;

        while (($csv = \fgetcsv($input, escape: '')) !== false) {
            ++$position;

            if ($position <= $processed) {
                continue;
            }

            if (\count($csv) !== \count($columns)) {
                $this->writeRow($db, $id, $position, $handler, [], 'Wrong number of columns.');

                continue;
            }

            $data = [];

            foreach ($columns as $index => $column) {
                $data[$column] = $csv[$index] ?? '';
            }

            if (!\mb_check_encoding($data, 'UTF-8')) {
                $this->writeRow($db, $id, $position, $handler, [], 'The row contains invalid UTF-8.');

                continue;
            }

            $shape = $schema->shape($data);
            $error = $shape['result']->isValid() ? null : $shape['result']->summary();
            $this->writeRow($db, $id, $position, $handler, $shape['value'], $error);
        }

        if (!\feof($input)) {
            throw new FrameworkException('Could not finish reading the CSV.');
        }
    }

    /** @param array<string, mixed> $data */
    private function writeRow(Connection $db, string $id, int $position, CsvImport $handler, array $data, ?string $error): void
    {
        $db->transaction(static function (Connection $db) use ($id, $position, $handler, $data, $error): void {
            $import = $db->table(self::TABLE)->where('id', $id)->whereNull('completed_at');

            if ($import->where('processed', $position - 1)->update(['processed' => $position, 'last_error' => null]) !== 1) {
                return;
            }

            $progress = $import->first() ?? throw new FrameworkException('Could not read CSV import progress.');

            if ($error === null) {
                $handler->import($db, $data);
                $import->update(['accepted' => (int) $progress['accepted'] + 1]);
            } else {
                $db->table(self::REJECTIONS)->insert([
                    'import_id' => $id,
                    'row_number' => $position + 1,
                    'errors' => \mb_strcut($error, 0, 4096, 'UTF-8'),
                ]);
                $import->update(['rejected' => (int) $progress['rejected'] + 1]);
            }
        });
    }

    /**
     * @param resource     $output
     * @param list<string> $row
     */
    private static function csv(mixed $output, array $row): void
    {
        if (\fputcsv($output, $row, escape: '') === false) {
            throw new FrameworkException('Could not write the CSV rejection report.');
        }
    }
}
