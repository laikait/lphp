<?php

declare(strict_types=1);

namespace App\Engine\Module;

/** Paths are relative to modules/. A persistent marker keeps qualified IDs stable across installations. */
final class ModulePath
{
    public const QUALIFIED = 'module.qualified';

    public static function valid(string $path): bool
    {
        foreach (\explode('/', $path) as $segment) {
            if (\preg_match(ModuleDefinition::NAME_PATTERN, $segment) !== 1) {
                return false;
            }
        }

        return true;
    }

    public static function id(string $path, bool $qualified): string
    {
        return $qualified ? \str_replace('/', '_', $path) : \basename($path);
    }

    /** @param list<string> $installed */
    public static function allocate(string $path, array $installed, bool $qualify = false): string
    {
        if (!self::valid($path)) {
            throw new \InvalidArgumentException('Use Product or a path such as Shop/Billing/Product.');
        }
        $taken = \array_map('strtolower', [...ModuleDiscovery::CORE, ...$installed]);
        $leaf = \basename($path);
        $id = self::id($path, $qualify || \in_array(\strtolower($leaf), $taken, true));
        if (\in_array(\strtolower($id), $taken, true)) {
            throw new \InvalidArgumentException("Module ID already in use: $id.");
        }

        return $id;
    }
}
