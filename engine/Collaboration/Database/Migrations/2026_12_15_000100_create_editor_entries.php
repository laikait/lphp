<?php

declare(strict_types=1);

use App\Engine\Collaboration\Collaboration;
use App\Engine\Database\Structure\Table;
use App\Engine\Database\Structure\Tables;
use App\Engine\Migration\Reversible;

return new class implements Reversible {
    public function up(Tables $tables): void
    {
        $tables->create(Collaboration::TABLE, static function (Table $table): void {
            $table->string('id', 64)->primary();
            $table->string('document_key', 64);
            $table->string('kind', 16);
            $table->integer('version');
            $table->string('parent_id', 64)->nullable();
            $table->string('author_key', 64);
            $table->string('author', 191);
            $table->bigInteger('created_at');
            $table->text('content');
            $table->text('anchor')->nullable();
            $table->integer('anchor_pos')->nullable();
            $table->string('decision', 12)->nullable();
            $table->string('reviewer_key', 64)->nullable();
            $table->string('reviewer', 191)->nullable();
            $table->bigInteger('reviewed_at')->nullable();
            $table->index('document_key', 'kind', 'version');
        });
    }

    public function down(Tables $tables): void
    {
        $tables->drop(Collaboration::TABLE);
    }
};
