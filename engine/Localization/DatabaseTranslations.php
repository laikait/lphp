<?php

declare(strict_types=1);

namespace App\Engine\Localization;

use App\Engine\Database\Connection;
use App\Engine\Database\Query\QueryBuilder;
use App\Engine\Database\Query\RawExpression;

final class DatabaseTranslations
{
    public const LOCALES = 'locales';

    public const MESSAGES = 'translations';

    public const MESSAGE_KEY = ['locale_code', 'namespace', 'scope', 'group_name', 'message_key'];

    /** Cap the number of resident bundles when a job cycles through locales. */
    private const MAX_GROUPS = 16;

    /** @var array<string, array<string, string|array<string, string>>> */
    private array $groups = [];

    /** @param \Closure(): Connection $connection */
    public function __construct(private readonly \Closure $connection) {}

    public function reset(): void
    {
        $this->groups = [];
    }

    public static function group(string $key): string
    {
        $parts = \explode('.', $key, 2);

        return isset($parts[1]) && $parts[0] !== '' ? $parts[0] : 'shared';
    }

    /** @return list<string> */
    public function locales(string $namespace, string $scope): array
    {
        $db = ($this->connection)();
        $locales = $db->table(self::LOCALES)->select('locales.code')->where('locales.is_enabled', true)->orderBy('locales.code');

        if ($namespace !== TranslationCatalog::ROOT || $scope !== '') {
            // One matching row per locale is enough: a join would read every message to find a few codes.
            $locales = $locales->where(new RawExpression(
                'EXISTS (SELECT 1 FROM translations WHERE translations.locale_code = locales.code'
                . ' AND translations.namespace = ? AND translations.scope = ?)',
                [$namespace, $scope],
            ));
        }

        $codes = [];
        foreach ($locales->cursor() as $row) {
            $codes[] = (string) $row['code'];
        }

        return $codes;
    }

    /** @return string|array<string, string>|null */
    public function message(string $namespace, string $locale, string $scope, string $key): string|array|null
    {
        $group = self::group($key);
        $cacheKey = \implode('|', [$locale, $namespace, $scope, $group]);

        if (!isset($this->groups[$cacheKey])) {
            if (\count($this->groups) >= self::MAX_GROUPS) {
                unset($this->groups[\array_key_first($this->groups)]);
            }

            $this->groups[$cacheKey] = $this->load($namespace, $locale, $scope, $group);
        }

        return $this->groups[$cacheKey][$key] ?? null;
    }

    private function scoped(string $namespace, string $scope): QueryBuilder
    {
        return ($this->connection)()->table(self::MESSAGES)->where('namespace', $namespace)->where('scope', $scope);
    }

    /** @return array<string, string|array<string, string>> */
    private function load(string $namespace, string $locale, string $scope, string $group): array
    {
        $rows = $this->scoped($namespace, $scope)
            ->where('locale_code', $locale)
            ->where('group_name', $group)
            ->select('message_key', 'message');

        $messages = [];
        $source = \implode('/', [$locale, $namespace, $scope, $group]);
        foreach ($rows->cursor() as $row) {
            $key = (string) $row['message_key'];
            $message = \json_decode((string) $row['message'], true);
            $messages[$key] = TranslationLoader::validate($message, $key, $source, database: true);
        }

        return $messages;
    }
}
