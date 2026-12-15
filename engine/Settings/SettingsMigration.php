<?php

declare(strict_types=1);

namespace App\Engine\Settings;

use App\Engine\Database\Structure\Table;
use App\Engine\Database\Structure\Tables;
use App\Engine\Migration\Reversible;

final class SettingsMigration implements Reversible
{
    public function up(Tables $tables): void
    {
        $tables->create('engine_settings', static function (Table $table): void {
            $table->string('id', 64)->primary();
            $table->string('setting_name', 191);
            $table->text('payload');
        });
    }

    public function down(Tables $tables): void
    {
        $tables->drop('engine_settings');
    }
}
