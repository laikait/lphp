<?php

declare(strict_types=1);

use App\Engine\Database\Structure\Table;
use App\Engine\Database\Structure\Tables;
use App\Engine\Migration\Reversible;
use App\Modules\Accounts\AccountRoles;
use App\Modules\Accounts\Accounts;

return new class implements Reversible {
    public function up(Tables $tables): void
    {
        $tables->create(AccountRoles::DEFINITIONS, static function (Table $table): void {
            $table->string('role', 40)->primary();
            $table->text('access');
            $table->bigInteger('created_at');
            $table->bigInteger('updated_at');
        });
        $tables->alter(Accounts::ROLES, static function (Table $table): void {
            $table->string('role_source', 16)->nullable();
        });
    }

    public function down(Tables $tables): void
    {
        $tables->raw("DELETE FROM starter_account_roles WHERE role_source = 'database'", 'mysql', 'pgsql', 'sqlite', 'sqlsrv');
        $tables->alter(Accounts::ROLES, static function (Table $table): void {
            $table->dropColumn('role_source');
        });
        $tables->drop(AccountRoles::DEFINITIONS);
    }
};
