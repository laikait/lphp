<?php

declare(strict_types=1);

namespace App\Engine\Localization;

use App\Engine\Database\Capability;
use App\Engine\Database\Connection;

final class TranslationImporter
{
    /** @var array<string, array{name: string, messages: array<string, string>}> */
    private const DEFAULTS = [
        'en' => [
            'name' => 'English',
            'messages' => [
                'updated' => 'Updated',
                'save' => 'Save',
                'cancel' => 'Cancel',
                'user_update_success' => ':user updated successfully',
            ],
        ],
        'bn' => [
            'name' => 'বাংলা',
            'messages' => [
                'updated' => 'আপডেট করা হয়েছে',
                'save' => 'সংরক্ষণ করুন',
                'cancel' => 'বাতিল করুন',
                'user_update_success' => ':user সফলভাবে আপডেট হয়েছে',
            ],
        ],
    ];

    public function __construct(private readonly Connection $db) {}

    /** @param array<string, string> $directories Namespace to legacy directory. */
    public function import(array $directories = []): void
    {
        $this->db->transaction(function () use ($directories): void {
            foreach ($directories as $namespace => $directory) {
                $this->importDirectory($namespace, $directory);
            }

            foreach (self::DEFAULTS as $locale => $default) {
                $this->store($locale, '', '', $default['messages'], customized: false);
            }
        });
    }

    private function importDirectory(string $namespace, string $directory): void
    {
        if (!\is_dir($directory)) {
            return;
        }

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        $loader = new TranslationLoader();

        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $name = $file->getBasename('.php');
            $locale = Locale::normalize($name);
            if ($locale === null || $locale !== $name) {
                continue;
            }

            $scope = \str_replace(DIRECTORY_SEPARATOR, '/', \substr($file->getPath(), \strlen(\rtrim($directory, '/\\')) + 1));
            if (!TranslationCatalog::validScope($scope)) {
                continue;
            }

            $this->store($locale, $namespace, $scope, $loader->load($file->getPathname()), customized: true);
            $loader->flush();
        }
    }

    /** @param array<string, string|array<string, string>> $messages */
    private function store(string $locale, string $namespace, string $scope, array $messages, bool $customized): void
    {
        $this->insertMissing(DatabaseTranslations::LOCALES, [
            'code' => $locale,
            'name' => self::DEFAULTS[$locale]['name'] ?? $locale,
        ], ['code']);

        $now = \gmdate('Y-m-d H:i:s');

        foreach ($messages as $key => $message) {
            $group = DatabaseTranslations::group($key);
            if (\mb_strlen($key) > 191 || \mb_strlen($group) > 64 || \strlen($scope) > 64 || \strlen($namespace) > 64 || \strlen($locale) > 64) {
                throw new LocalizationException(\sprintf('Translation %s/%s/%s/%s exceeds the database key length.', $locale, $namespace, $scope, $key));
            }

            $identity = [
                'locale_code' => $locale,
                'namespace' => $namespace,
                'scope' => $scope,
                'group_name' => $group,
                'message_key' => $key,
            ];
            $values = [
                'message' => \json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'is_customized' => $customized,
                'updated_at' => $now,
            ];
            $this->insertMissing(DatabaseTranslations::MESSAGES, $identity + $values, DatabaseTranslations::MESSAGE_KEY);

            $row = $this->db->table(DatabaseTranslations::MESSAGES)->where('is_customized', false);
            foreach ($identity as $column => $value) {
                $row = $row->where($column, $value);
            }

            if ($customized || ($row->select('message')->first()['message'] ?? $values['message']) !== $values['message']) {
                $row->update($values);
            }
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $key
     */
    private function insertMissing(string $table, array $row, array $key): void
    {
        $query = $this->db->table($table);
        if ($this->db->supports(Capability::Upsert)) {
            $query->upsert([$row], $key, []);

            return;
        }

        $existing = $query;
        foreach ($key as $column) {
            $existing = $existing->where($column, $row[$column]);
        }
        if (!$existing->exists()) {
            $query->insert($row);
        }
    }
}
