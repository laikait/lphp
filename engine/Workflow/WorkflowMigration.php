<?php

declare(strict_types=1);

namespace App\Engine\Workflow;

use App\Engine\Database\Structure\Table;
use App\Engine\Database\Structure\Tables;
use App\Engine\Migration\Reversible;

final class WorkflowMigration implements Reversible
{
    public const NAME = '2026_11_29_000001_create_workflow_tables';

    public function up(Tables $tables): void
    {
        self::create($tables, Idempotency::TABLE, static function (Table $table): void {
            $table->string('id', 64)->primary();
            $table->string('fingerprint', 64);
            $table->bigInteger('expires_at')->index();
            $table->integer('response_status')->nullable();
            $table->text('response_body')->nullable();
            $table->text('response_headers')->nullable();
        });
        self::create($tables, WebhookInbox::TABLE, static function (Table $table): void {
            $table->string('id', 64)->primary();
            $table->string('source', 150);
            $table->bigInteger('received_at');
            $table->string('job_id', 64)->nullable();
        });
        self::create($tables, AuditHistory::TABLE, static function (Table $table): void {
            $table->string('id', 32)->primary();
            $table->string('actor', 150);
            $table->string('action', 150);
            $table->string('entity', 100);
            $table->string('entity_id', 150);
            $table->bigInteger('occurred_at');
            $table->text('before_data');
            $table->text('after_data');
            $table->index('entity', 'entity_id', 'occurred_at');
        });
        self::create($tables, CsvImports::TABLE, static function (Table $table): void {
            $table->string('id', 32)->primary();
            $table->string('disk', 100);
            $table->text('path');
            $table->string('handler', 255);
            $table->string('source_hash', 64)->nullable();
            $table->integer('processed')->default(0);
            $table->integer('accepted')->default(0);
            $table->integer('rejected')->default(0);
            $table->bigInteger('created_at');
            $table->bigInteger('completed_at')->nullable();
            $table->string('last_error', 255)->nullable();
        });
        self::create($tables, CsvImports::REJECTIONS, static function (Table $table): void {
            $table->string('import_id', 32);
            $table->integer('row_number');
            $table->text('errors');
            $table->index('import_id', 'row_number');
        });
    }

    public function down(Tables $tables): void
    {
        foreach ([CsvImports::REJECTIONS, CsvImports::TABLE, AuditHistory::TABLE, WebhookInbox::TABLE, Idempotency::TABLE] as $name) {
            if ($tables->exists($name)) {
                $tables->drop($name);
            }
        }
    }

    /** @param \Closure(Table): void $columns */
    private static function create(Tables $tables, string $name, \Closure $columns): void
    {
        if (!$tables->exists($name)) {
            $tables->create($name, $columns);
        }
    }
}
