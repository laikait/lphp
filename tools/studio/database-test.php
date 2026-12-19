<?php

declare(strict_types=1);

use App\Engine\Database\Connection;
use App\Engine\Database\ConnectionConfig;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/Schema.php';
require __DIR__ . '/Explorer.php';
require __DIR__ . '/DataWorkbench.php';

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
    ['name'=>'priority','type'=>'integer','nullable'=>true],
    ['name' => 'manager_id','type' => 'bigInteger','nullable'=>true],
]]);
$done = [];
try {
    foreach ([$first,$second] as $migration) {
        $migration->up($db->tables());
        $done[] = $migration;
    }
    $db->table($parent)->insert(['title' => 'Studio']);
    $db->table($child)->insert(['team_id' => 1,'label' => 'Owner']);
    $query = DataWorkbench::run($db, [
        'table'=>$child, 'columns'=>["$child.label","$parent.title"],
        'joins'=>[['join'=>$parent, 'left'=>"$child.team_id", 'right'=>"$parent.id"]],
        'sortBy'=>'Label', 'limit'=>25,
    ], true);
    $page = $db->select($query['sql'] . ' OFFSET 0', $query['bindings']);
    if (array_values($page[0] ?? []) !== ['Owner','Studio'] || $db->select($query['sql'] . ' OFFSET 25', $query['bindings'])) {
        throw new RuntimeException('Unexpected paginated provider or joined column order.');
    }
    $options = ['table' => $child,'alter' => true,'column' => 'label'];
    foreach ([['operation' => 'unique','additional' => 'team_id'],['operation' => 'rename','target' => 'display_name'],['operation' => 'add','fields' => [['name' => 'notes','type' => 'text','nullable' => true]]]] as $edit) {
        $migration = $build($edit + $options);
        $migration->up($db->tables());
        $migration->down($db->tables());
    }
    if ($db->driver()==='mysql') {
        $read = static fn()=>array_column(Explorer::browse($db, [])['tables'][$child], null, 'name')['priority'];
        $column = $read();
        $wide = $build(['operation'=>'widen','driver'=>'mysql','column'=>'priority','fromType'=>$column['sql']]+$column+$options);
        $wide->up($db->tables());
        if ($read()['sql']!=='bigint' || !$read()['nullable']) throw new RuntimeException('Unexpected MySQL widened column.');
        $wide->down($db->tables());
        if ($read()['sql']!=='int') throw new RuntimeException('MySQL rollback failed.');
    }
    if ($db->driver() === 'pgsql') {
        $wide = $build(['operation'=>'widen','driver'=>'pgsql','fromType'=>'character varying','size'=>60] + $options);
        $wide->up($db->tables());
        $check = static fn()=>array_column(Explorer::browse($db, [])['tables'][$child], null, 'name')['label'];
        if ($check()['sql'] !== 'text') {
            throw new RuntimeException('Unexpected widened column type.');
        }
        $wide->down($db->tables());
        if ((int) $check()['size'] !== 60) {
            throw new RuntimeException('Could not restore original column length.');
        }
    }
    if (in_array($db->driver(), ['mysql','pgsql'], true)) {
        $foreign = $build(['operation'=>'foreign','target'=>$parent,'column'=>'manager_id','onDelete'=>'set null'] + $options);
        $foreign->up($db->tables());
        $edge = ['from'=>"$child.manager_id",'to'=>"$parent.id"];
        if (!in_array($edge, Explorer::browse($db, [])['relations'], true)) {
            throw new RuntimeException('New relationship is missing.');
        }
        $foreign->down($db->tables());
        if (in_array($edge, Explorer::browse($db, [])['relations'], true)) {
            throw new RuntimeException('Relationship rollback failed.');
        }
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
