<?php

declare(strict_types=1);

use App\Engine\Database\Structure\Table;
use App\Engine\Database\Structure\Tables;
use App\Engine\Migration\Reversible;
use App\Modules\Accounts\Accounts;

return new class implements Reversible {
    public function up(Tables $tables): void
    {
        $tables->create(Accounts::SOCIAL_LINKS, static function (Table $table): void {
            $table->string('identity_key', 64)->primary();
            $table->string('account_id', 32);
            $table->bigInteger('created_at');
            $table->index('account_id');
            $table->foreign('account_id')->references(Accounts::USERS)->onDelete('cascade');
        });
    }

    public function down(Tables $tables): void
    {
        $tables->drop(Accounts::SOCIAL_LINKS);
    }
};
