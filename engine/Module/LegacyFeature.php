<?php

declare(strict_types=1);

namespace App\Engine\Module;

use App\Engine\Container\Container;
use App\Engine\Container\ServiceRegistrar;

final class LegacyFeature
{
    /** @param class-string $class */
    public static function singleton(ServiceRegistrar $services, string $class): void
    {
        $services->singleton($class);
        $legacy = 'App\\Modules\\' . \substr($class, \strlen('App\\Engine\\'));
        // A parameter type check does not autoload an alias by itself.
        if (!\class_exists($legacy, false)) {
            \class_alias($class, $legacy);
        }
        $services->factory($legacy, static fn(Container $container): object => $container->get($class));
    }

    public static function load(string $class): void
    {
        $prefix = 'App\\Modules\\';
        if (!\str_starts_with($class, $prefix)) {
            return;
        }
        $relative = \substr($class, \strlen($prefix));
        [$id, $name] = \explode('\\', $relative, 2) + [1 => ''];
        if (!\in_array($id, ModuleDiscovery::CORE, true) || $name === '') {
            return;
        }
        $target = 'App\\Engine\\' . $relative;
        if ($id === 'Transfers' && \in_array($name, ['WorkspaceRecordsImport', 'WorkspaceRecordsExport'], true)) {
            $target = $prefix . 'Workspaces\\' . $name;
        }
        if (\class_exists($target) || \interface_exists($target)) {
            \class_alias($target, $class);
        }
    }
}
