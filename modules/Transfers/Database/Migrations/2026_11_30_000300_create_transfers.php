<?php

declare(strict_types=1);

use App\Engine\Database\Structure\Table;
use App\Engine\Database\Structure\Tables;
use App\Engine\Migration\Reversible;
use App\Modules\Transfers\Transfers;

return new class implements Reversible {
    public function up(Tables $tables): void
    {
        $tables->create(Transfers::TABLE, static function (Table $table): void {
            $table->string('id', 32)->primary();
            $table->text('owner');
            $table->string('owner_key', 64);
            $table->string('workspace_id', 32)->nullable();
            $table->string('kind', 10);
            $table->string('type', 64);
            $table->string('state', 16);
            $table->string('disk', 64);
            $table->text('path')->nullable();
            $table->string('import_id', 32)->nullable();
            $table->bigInteger('created_at');
            $table->bigInteger('expires_at');
            $table->bigInteger('cleaned_at')->nullable();
            $table->text('last_error')->nullable();
            $table->index('owner_key', 'workspace_id', 'created_at');
            $table->index('expires_at', 'cleaned_at');
        });
    }

    public function down(Tables $tables): void
    {
        $tables->drop(Transfers::TABLE);
    }
};
