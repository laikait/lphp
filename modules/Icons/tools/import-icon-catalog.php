<?php

declare(strict_types=1);

use App\Modules\Icons\IconCatalog;
use App\Modules\Icons\SvgIcon;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$arguments = $_SERVER['argv'] ?? [];
$tabler = $arguments[1] ?? null;
$flags = $arguments[2] ?? null;
if (count($arguments) !== 3 || !is_string($tabler) || !is_string($flags)) {
    fwrite(STDERR, "Usage: php modules/Icons/tools/import-icon-catalog.php <extracted @tabler/icons package> <extracted flag-icons package>\n");
    exit(1);
}

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$destination = dirname(__DIR__) . '/catalog';
$sources = [
    'ui' => ['outline' => $tabler . '/icons/outline', 'filled' => $tabler . '/icons/filled'],
    'flag' => ['4x3' => $flags . '/flags/4x3', '1x1' => $flags . '/flags/1x1'],
];
$metadata = [
    'ui' => decode($tabler . '/icons.json'),
    'flag' => array_column(decode($flags . '/country.json'), null, 'code'),
];
$licenses = ['TABLER-LICENSE.txt' => readSource($tabler . '/LICENSE'), 'FLAGS-LICENSE.txt' => readSource($flags . '/LICENSE')];
$versions = ['ui' => decode($tabler . '/package.json')['version'], 'flag' => decode($flags . '/package.json')['version']];
$output = [];

foreach ($sources as $pack => $variants) {
    $index = [];
    foreach ($variants as $variant => $directory) {
        $geometry = [];
        $files = glob($directory . '/*.svg');
        if (!$files) {
            throw new RuntimeException('No icons in ' . $directory);
        }
        foreach ($files as $file) {
            $slug = basename($file, '.svg');
            if (preg_match('/\A[a-z0-9][a-z0-9_-]{0,99}\z/', $slug) !== 1) {
                throw new RuntimeException('Unsupported icon slug: ' . $slug);
            }
            try {
                $geometry[IconCatalog::shard($slug)][$slug] = SvgIcon::parse(readSource($file), import: true);
            } catch (InvalidArgumentException $problem) {
                throw new RuntimeException($file . ': ' . $problem->getMessage(), previous: $problem);
            }

            $details = $metadata[$pack][$slug] ?? [];
            $index[$slug] ??= [
                'name' => $pack === 'ui' ? $slug : 'flag:' . $slug,
                'title' => $pack === 'ui'
                    ? ucwords(str_replace(['-', '_'], ' ', $slug)) : ($details['name'] ?? strtoupper($slug)),
                'category' => $details['category'] ?? $details['continent'] ?? ($pack === 'ui' ? 'Miscellaneous' : 'Regions'),
                'variants' => [],
                'keywords' => $details['tags'] ?? array_values(array_filter([$details['capital'] ?? null], 'is_string')),
            ];
            $index[$slug]['variants'][] = $variant;
        }
        foreach ($geometry as $shard => $icons) {
            ksort($icons, SORT_STRING);
            $rows = [];
            foreach ($icons as $slug => $svg) {
                $rows[] = encode((string) $slug) . ':' . encode($svg);
            }
            $output[$pack . '-' . $variant . '-' . $shard . '.json'] = "{\n" . implode(",\n", $rows) . "\n}\n";
        }
        printf("%s %s: %d SVGs\n", $pack, $variant, count($files));
    }
    ksort($index, SORT_STRING);
    $output[$pack . '-index.json'] = "[\n" . implode(",\n", array_map(encode(...), $index)) . "\n]\n";
}

if (!is_dir($destination) && !mkdir($destination, 0775, true)) {
    throw new RuntimeException('Could not create ' . $destination);
}
foreach ($output + $licenses + ['versions.json' => encode($versions) . "\n"] as $name => $contents) {
    if (file_put_contents($destination . '/' . $name, $contents) !== strlen($contents)) {
        throw new RuntimeException('Could not write ' . $name);
    }
}
foreach (glob($destination . '/{ui,flag}-*.json', GLOB_BRACE) ?: [] as $old) {
    if (!isset($output[basename($old)]) && !unlink($old)) {
        throw new RuntimeException('Could not remove obsolete shard ' . $old);
    }
}

function readSource(string $path): string
{
    $contents = file_get_contents($path);

    return $contents === false ? throw new RuntimeException('Could not read ' . $path) : $contents;
}

/** @return array<array-key, mixed> */
function decode(string $path): array
{
    return json_decode(readSource($path), true, 512, JSON_THROW_ON_ERROR);
}

function encode(mixed $value): string
{
    return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}
