<?php

declare(strict_types=1);

use App\Engine\Database\Structure\Table;
use App\Engine\Database\Structure\Tables;
use App\Engine\Migration\Reversible;
use App\Modules\Notifications\Notifications;

return new class implements Reversible {
    public function up(Tables $tables): void
    {
        $tables->create(Notifications::TABLE, static function (Table $table): void {
            $table->string('id', 64)->primary();
            $table->string('recipient_key', 64);
            $table->string('title', 200);
            $table->text('message');
            $table->string('target_route', 191)->nullable();
            $table->text('target_parameters');
            $table->bigInteger('created_at');
            $table->bigInteger('read_at')->nullable();
            $table->index('recipient_key', 'created_at', 'id');
            $table->index('recipient_key', 'read_at');
        });
    }

    public function down(Tables $tables): void
    {
        $tables->drop(Notifications::TABLE);
    }
};
