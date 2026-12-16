<?php

declare(strict_types=1);

use App\Engine\Module\Version;
use App\Engine\Module\VersionConstraint;

final class Packages
{
    public static function metadata(string $entry): array
    {
        preg_match('~->version\(\s*[\'"]([\d.]+)[\'"]~', $entry, $match);
        $version = $match[1] ?? '0.0.0';
        $dependencies = [];
        preg_match_all('~->requires\(\s*[\'"](\w+)[\'"](?:,\s*[\'"]([^\'"]+)[\'"])?\s*\)~', $entry, $requires, PREG_SET_ORDER);
        foreach ($requires as $require) {
            $dependencies[$require[1]] = $require[2] ?? '*';
        }
        return compact('version', 'dependencies');
    }

    public static function export(string $module, array $files, bool $group = false): array
    {
        $manifest = ($group ? [] : self::metadata($files['module.php'])) + ['module' => $module, 'format' => $group ? 2 : 1,
            'php' => '8.2.0', 'files' => array_map(static fn($body) => hash('sha256', $body), $files)];
        $path = tempnam(sys_get_temp_dir(), 'lphp-zip');
        try {
            $zip = new ZipArchive();
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not create ZIP.');
            }
            $zip->addFromString('studio-manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            foreach ($files as $name => $body) {
                $zip->addFromString($name, $body);
            }
            if (!$zip->close() || filesize($path) > 6000000) {
                throw new RuntimeException('ZIP exceeds 6 MB or could not be written.');
            }
            return ['archive' => base64_encode(file_get_contents($path)), 'manifest' => $manifest];
        } finally {
            @unlink($path);
        }
    }

    public static function unpack(string $archive): array
    {
        $path = tempnam(sys_get_temp_dir(), 'lphp-zip');
        try {
            $zip = new ZipArchive();
            $bytes = base64_decode($archive, true);
            if (!$bytes || strlen($bytes) > 6000000 || !file_put_contents($path, $bytes)
                || $zip->open($path, ZipArchive::RDONLY) !== true || $zip->numFiles > 351) {
                throw new InvalidArgumentException('Choose a Studio ZIP under 6 MB.');
            }
            $total = 0;
            $files = $seen = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                $size = $zip->statIndex($i)['size'];
                $total += $size;
                if (!preg_match(Changes::SOURCE, $name) || $size > 512000 || $total > 6000000 || isset($seen[strtolower($name)])) {
                    throw new InvalidArgumentException("Unsupported ZIP entry $name.");
                }
                $seen[strtolower($name)] = true;
                $files[$name] = $zip->getFromIndex($i, 512001);
                if (!is_string($files[$name]) || !mb_check_encoding($files[$name], 'UTF-8')) {
                    throw new RuntimeException('Archive contains unreadable source.');
                }
            }
            $zip->close();
            $manifest = json_decode($files['studio-manifest.json'] ?? '{}', true, 12, JSON_THROW_ON_ERROR);
            unset($files['studio-manifest.json']);
            if (!in_array($manifest['format'] ?? null, [1,2], true) || version_compare(PHP_VERSION, $manifest['php'], '<')
                || $manifest['files'] !== array_map(static fn($body) => hash('sha256', $body), $files)
                || ($manifest['format'] === 1 && (!isset($files['module.php']) || array_intersect_key($manifest, ['version' => 1, 'dependencies' => 1]) != self::metadata($files['module.php'])))) {
                throw new RuntimeException('Package format, requirements or checksums do not match.');
            }
            return compact('files', 'manifest');
        } finally {
            @unlink($path);
        }
    }

    public static function check(array $manifest, array $versions, bool $upgrade, string $id): void
    {
        foreach ($manifest['dependencies'] as $name => $constraint) {
            if (!isset($versions[$name]) || !VersionConstraint::parse($constraint)->allows(Version::parse($versions[$name]))) {
                throw new RuntimeException("Requires $name $constraint.");
            }
        }
        if ($upgrade && Version::parse($manifest['version'])->compare(Version::parse($versions[$id])) <= 0) {
            throw new RuntimeException('The installed version is the same or newer.');
        }
    }
}
