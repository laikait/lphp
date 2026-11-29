<?php

declare(strict_types=1);

namespace App\Engine\Queue;

use App\Engine\Database\Structure\Table;
use App\Engine\Database\Structure\Tables;
use App\Engine\Migration\Reversible;

/** Gives each reservation a unique identity, including after a manual retry. */
final class QueueReservationMigration implements Reversible
{
    public const NAME = '2026_09_19_000004_add_queue_reservation';

    public function __construct(private readonly string $table) {}

    public function up(Tables $tables): void
    {
        $tables->alter($this->table, static function (Table $table): void {
            $table->string('reservation', 32)->nullable();
        });
    }

    public function down(Tables $tables): void
    {
        $tables->alter($this->table, static fn(Table $table) => $table->dropColumn('reservation'));
    }
}
