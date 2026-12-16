<?php

declare(strict_types=1);

use App\Engine\Database\Connection;
use App\Engine\Database\ConnectionConfig;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/Schema.php';
require __DIR__ . '/Explorer.php';

$dsn = getenv('STUDIO_TEST_DSN') ?: 'sqlite::memory:';
$db = new Connection(ConnectionConfig::of('studio', $dsn, getenv('STUDIO_TEST_USER') ?: '', getenv('STUDIO_TEST_PASSWORD') ?: ''));
$prefix = 'studio_' . bin2hex(random_bytes(4));
$parent = $prefix . '_teams';
$child = $prefix . '_people';
$build = static function (array $data) {
    $file = tempnam(sys_get_temp_dir(), 'studio-test-');
    try {
        file_put_contents($file, array_values(Schema::migration($data, '2026_01_01_000000'))[0]);
        return require $file;
    } finally {
        unlink($file);
    }
};
$first = $build(['table' => $parent,'fields' => [['name' => 'title','type' => 'string','size' => 60]]]);
$second = $build(['table' => $child,'fields' => [
    ['name' => 'team_id','type' => 'bigInteger','references' => $parent,'index' => 'index'],
    ['name' => 'label','type' => 'string','size' => 60],
]]);
$done = [];
try {
    foreach ([$first,$second] as $migration) {
        $migration->up($db->tables());
        $done[] = $migration;
    }
    $db->table($parent)->insert(['title' => 'Studio']);
    $db->table($child)->insert(['team_id' => 1,'label' => 'Owner']);
    $options = ['table' => $child,'alter' => true,'column' => 'label'];
    foreach ([['operation' => 'unique','additional' => 'team_id'],['operation' => 'rename','target' => 'display_name'],['operation' => 'add','fields' => [['name' => 'notes','type' => 'text','nullable' => true]]]] as $edit) {
        $migration = $build($edit + $options);
        $migration->up($db->tables());
        $migration->down($db->tables());
    }
    $schema = Explorer::browse($db, ['table' => $child]);
    if (($schema['rows'][0]['label'] ?? '') !== 'Owner' || !in_array(['from' => "$child.team_id",'to' => "$parent.id"], $schema['relations'], true)) {
        throw new RuntimeException('Incorrect records or foreign key metadata.');
    }
    $build(['operation' => 'drop','confirmDrop' => "$child.label"] + $options)->up($db->tables());
    echo $db->driver() . " Studio migration checks passed\n";
} finally {
    foreach (array_reverse($done) as $migration) {
        $migration->down($db->tables());
    }
}
