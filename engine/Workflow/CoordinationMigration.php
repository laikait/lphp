<?php

declare(strict_types=1);

namespace App\Engine\Workflow;

use App\Engine\Database\Structure\Table;
use App\Engine\Database\Structure\Tables;
use App\Engine\Migration\Reversible;
use App\Engine\Scheduler\Locks\DatabaseLock;
use App\Engine\Security\Counters\DatabaseStore;

/** @internal Each selected coordination store has its own migration record. */
final class CoordinationMigration implements Reversible
{
    public const COUNTERS = '2026_11_30_000001_create_rate_counters';
    public const SCHEDULER = '2026_11_30_000002_create_schedule_locks';

    public function __construct(private readonly bool $scheduler) {}

    public function up(Tables $tables): void
    {
        $tables->create($this->table(), function (Table $table): void {
            $table->string('id', 64)->primary();
            $table->bigInteger('expires_at');
            if ($this->scheduler) {
                $table->string('kind', 16);
                $table->text('task_key');
                $table->string('owner', 64)->nullable();
                $table->index('kind', 'expires_at');
            } else {
                $table->bigInteger('hits');
                $table->index('expires_at');
            }
        });
    }

    public function down(Tables $tables): void
    {
        $tables->drop($this->table());
    }

    private function table(): string
    {
        return $this->scheduler ? DatabaseLock::TABLE : DatabaseStore::TABLE;
    }
}
