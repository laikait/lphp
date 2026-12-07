<?php

declare(strict_types=1);

namespace App\Engine\Localization;

use App\Engine\Database\Structure\Table;
use App\Engine\Database\Structure\Tables;
use App\Engine\Migration\Reversible;

final class TranslationTableMigration implements Reversible
{
    public const NAME = '2026_12_08_000000_create_translation_tables';

    public function up(Tables $tables): void
    {
        if (!$tables->exists(DatabaseTranslations::LOCALES)) {
            $tables->create(DatabaseTranslations::LOCALES, static function (Table $table): void {
                $table->string('code', 64)->primary();
                $table->string('name', 100);
                $table->boolean('is_enabled')->default(true);
            });
        }

        if (!$tables->exists(DatabaseTranslations::MESSAGES)) {
            $tables->create(DatabaseTranslations::MESSAGES, static function (Table $table): void {
                $table->string('locale_code', 64);
                $table->string('namespace', 64)->default('');
                $table->string('scope', 64)->default('');
                $table->string('group_name', 64);
                $table->string('message_key', 191);
                $table->text('message');
                $table->boolean('is_customized')->default(false);
                $table->dateTime('updated_at');
                $table->primary(...DatabaseTranslations::MESSAGE_KEY);
                $table->foreign('locale_code')->references(DatabaseTranslations::LOCALES, 'code')->onDelete('cascade');
            });
        }
    }

    public function down(Tables $tables): void
    {
        $tables->drop(DatabaseTranslations::MESSAGES);
        $tables->drop(DatabaseTranslations::LOCALES);
    }
}
