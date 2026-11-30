<?php

declare(strict_types=1);

use App\Engine\Database\Structure\Table;
use App\Engine\Database\Structure\Tables;
use App\Engine\Migration\Reversible;
use App\Modules\Workspaces\Workspaces;

return new class implements Reversible {
    public function up(Tables $tables): void
    {
        $tables->create(Workspaces::WORKSPACES, static function (Table $table): void {
            $table->string('id', 32)->primary();
            $table->string('name', 120);
        });
        $tables->create(Workspaces::MEMBERS, static function (Table $table): void {
            $table->string('workspace_id', 32);
            $table->string('user_id', 191);
            $table->string('user_key', 64);
            $table->string('role', 40);
            $table->unique('workspace_id', 'user_key');
            $table->index('user_key');
            $table->foreign('workspace_id')->references(Workspaces::WORKSPACES)->onDelete('cascade');
        });
        $tables->create(Workspaces::INVITES, static function (Table $table): void {
            $table->string('id', 64)->primary();
            $table->string('workspace_id', 32);
            $table->string('email', 254);
            $table->string('role', 40);
            $table->bigInteger('expires_at');
            $table->bigInteger('used_at')->nullable();
            $table->foreign('workspace_id')->references(Workspaces::WORKSPACES)->onDelete('cascade');
        });
        $tables->create(Workspaces::RECORDS, static function (Table $table): void {
            $table->string('workspace_id', 32);
            $table->string('id', 64);
            $table->text('value');
            $table->unique('workspace_id', 'id');
            $table->foreign('workspace_id')->references(Workspaces::WORKSPACES)->onDelete('cascade');
        });
    }

    public function down(Tables $tables): void
    {
        $tables->drop(Workspaces::RECORDS);
        $tables->drop(Workspaces::INVITES);
        $tables->drop(Workspaces::MEMBERS);
        $tables->drop(Workspaces::WORKSPACES);
    }
};
