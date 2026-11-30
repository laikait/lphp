<?php

declare(strict_types=1);

use App\Engine\Database\Structure\Table;
use App\Engine\Database\Structure\Tables;
use App\Engine\Migration\Reversible;
use App\Modules\Accounts\Accounts;

return new class implements Reversible {
    public function up(Tables $tables): void
    {
        $tables->create(Accounts::USERS, static function (Table $table): void {
            $table->string('id', 32)->primary();
            $table->string('email', 254);
            $table->unique('email');
            $table->string('name', 120);
            $table->string('password_hash');
            $table->bigInteger('verified_at')->nullable();
            $table->text('totp_secret')->nullable();
            $table->bigInteger('totp_step')->nullable();
            $table->text('recovery_hashes')->nullable();
        });
        $tables->create(Accounts::ROLES, static function (Table $table): void {
            $table->string('account_id', 32);
            $table->string('role', 40);
            $table->unique('account_id', 'role');
            $table->foreign('account_id')->references(Accounts::USERS);
        });
        $tables->create(Accounts::INVITES, static function (Table $table): void {
            $table->string('id', 64)->primary();
            $table->string('token_hash', 64);
            $table->unique('token_hash');
            $table->string('email', 254);
            $table->string('role', 40);
            $table->bigInteger('expires_at');
            $table->bigInteger('used_at')->nullable();
        });
    }

    public function down(Tables $tables): void
    {
        $tables->drop(Accounts::INVITES);
        $tables->drop(Accounts::ROLES);
        $tables->drop(Accounts::USERS);
    }
};
