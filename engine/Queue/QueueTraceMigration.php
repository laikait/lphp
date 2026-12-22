<?php

declare(strict_types=1);

namespace App\Engine\Queue;

use App\Engine\Database\Structure\Table;
use App\Engine\Database\Structure\Tables;
use App\Engine\Migration\Reversible;

/**
 * Lets a queued job carry the W3C traceparent of the work that queued it.
 *
 * Run for the database queue's table and for the outbox's, which share a
 * shape. 55 characters is a version-00 traceparent exactly.
 */
final class QueueTraceMigration implements Reversible
{
    public const NAME = '2026_12_22_000001_add_queue_trace_parent';

    public const OUTBOX_NAME = '2026_12_22_000002_add_outbox_trace_parent';

    public function __construct(private readonly string $table) {}

    public function up(Tables $tables): void
    {
        $tables->alter($this->table, static function (Table $table): void {
            $table->string('trace_parent', 55)->nullable();
        });
    }

    public function down(Tables $tables): void
    {
        $tables->alter($this->table, static fn(Table $table) => $table->dropColumn('trace_parent'));
    }
}
