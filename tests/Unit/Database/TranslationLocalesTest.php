<?php

declare(strict_types=1);

namespace App\Tests\Unit\Database;

use App\Engine\Database\Connection;
use App\Engine\Database\ConnectionConfig;
use App\Engine\Database\Structure\Tables;
use App\Engine\Localization\DatabaseTranslations;
use App\Engine\Localization\TranslationCatalog;
use App\Engine\Localization\TranslationTableMigration;
use App\Tests\Support\TestDatabases;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;

/**
 * DatabaseTranslations::locales() on every database the run can reach: SQLite always, a server when DB_TEST_* names
 * one (see TestDatabases). Its condition is hand-written SQL, so each dialect has to be asked.
 */
final class TranslationLocalesTest extends TestCase
{
    private ?Connection $db = null;

    protected function tearDown(): void
    {
        // Set only once the tables are known to be this test's own.
        if ($this->db !== null) {
            (new TranslationTableMigration())->down(new Tables($this->db));
            $this->db = null;
        }

        parent::tearDown();
    }

    #[DataProviderExternal(TestDatabases::class, 'available')]
    public function test_locales_are_the_enabled_ones_with_a_word_in_that_namespace_and_scope(ConnectionConfig $config): void
    {
        $db = $this->tables($config);

        // Not in alphabetical order, so the order asked for is the query's.
        foreach (['fr' => true, 'en' => true, 'bn' => false, 'de' => true] as $code => $enabled) {
            $db->table(DatabaseTranslations::LOCALES)->insert(['code' => $code, 'name' => $code, 'is_enabled' => $enabled]);
        }

        // Two words each, so a locale listed once per word would show. "bn" is switched off, "de" has no words.
        foreach (['save', 'cancel'] as $key) {
            $this->word($db, 'en', '', 'client', $key);
            $this->word($db, 'fr', '', 'client', $key);
            $this->word($db, 'bn', '', 'client', $key);
            $this->word($db, 'en', '', 'admin', $key);
            $this->word($db, 'fr', 'Chat', '', $key);
        }

        $translations = new DatabaseTranslations(static fn(): Connection => $db);
        $root = TranslationCatalog::ROOT;

        self::assertSame(['de', 'en', 'fr'], $translations->locales($root, ''), 'the root lists every enabled locale, words or not');
        self::assertSame(['en', 'fr'], $translations->locales($root, 'client'));
        self::assertSame(['en'], $translations->locales($root, 'admin'), 'words in another scope do not count');
        self::assertSame(['fr'], $translations->locales('Chat', ''), 'nor do words in another namespace');
        self::assertSame([], $translations->locales('Chat', 'client'), 'both have to match on the same word');
        self::assertSame([], $translations->locales($root, 'nowhere'));
    }

    private function tables(ConnectionConfig $config): Connection
    {
        $db = new Connection($config);
        $tables = new Tables($db);

        foreach ([DatabaseTranslations::LOCALES, DatabaseTranslations::MESSAGES] as $table) {
            self::assertFalse($tables->exists($table), \sprintf('"%s" is already in this database: point DB_TEST_* at an empty scratch one.', $table));
        }

        $this->db = $db;
        (new TranslationTableMigration())->up($tables);

        return $db;
    }

    private function word(Connection $db, string $locale, string $namespace, string $scope, string $key): void
    {
        $db->table(DatabaseTranslations::MESSAGES)->insert([
            'locale_code' => $locale,
            'namespace' => $namespace,
            'scope' => $scope,
            'group_name' => DatabaseTranslations::group($key),
            'message_key' => $key,
            'message' => '"' . $key . '"',
            'is_customized' => false,
            'updated_at' => '2026-01-01 00:00:00',
        ]);
    }
}
