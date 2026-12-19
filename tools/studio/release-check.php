<?php

declare(strict_types=1);

/** Assemble only development runtime files and exercise a clean extraction and an upgrade. */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/Studio.php';

$target = $argv[1] ?? '';
if (!str_ends_with($target, '.zip') || file_exists($target)) {
    throw new RuntimeException('Choose a new Studio ZIP path.');
}
$zip = new ZipArchive();
if ($zip->open($target, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
    throw new RuntimeException('Cannot create development archive.');
}
$hashes = [];
foreach (glob(__DIR__ . '/*') as $source) {
    $name = basename($source);
    if (!is_file($source) || is_link($source) || !preg_match('/\.(php|js|html|stub|txt|css)$/D', $name)
        || in_array($name, ['release-check.php','database-test.php','StudioTest.php','editor-src.js'], true)) {
        continue;
    }
    $path = "tools/studio/$name";
    $hashes[$path] = hash_file('sha256', $source);
    if (!$zip->addFile($source, $path)) {
        throw new RuntimeException("Cannot add $path");
    }
}
$zip->addFromString('tools/studio/manifest.json', json_encode(['studio'=>Studio::VERSION,'schema'=>Registry::VERSION,'framework' => App\Engine\Core\Application::VERSION,'files' => $hashes], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
if (!$zip->close() || $zip->open($target, ZipArchive::RDONLY) !== true) {
    throw new RuntimeException('Cannot verify archive.');
}
$dir = sys_get_temp_dir() . '/studio-release-' . bin2hex(random_bytes(8));
mkdir($dir, 0700);
try {
    mkdir("$dir/modules");
    foreach (['install','upgrade'] as $step) {
        if ($step === 'upgrade') {
            if (isset($argv[2])) {
                $old = realpath($argv[2]);
                if (!$old || !is_file("$old/Studio.php")) {
                    throw new RuntimeException('Choose a previous Studio source directory.');
                }
                foreach (glob("$old/*") as $source) {
                    if (is_file($source)) {
                        copy($source, "$dir/tools/studio/" . basename($source));
                    }
                }
                $build = <<<'PHP'
require $argv[1];
require $argv[2];
$studio = new Studio($argv[3]);
$request = ['action'=>'generate','kind'=>'module','module'=>'Older','crud'=>true,'table'=>'legacy_items',
    'parts'=>['database','templates','http'],'fields'=>[['name'=>'label','type'=>'string','size'=>60]]];
$studio->handle($request + $studio->handle($request));
PHP;
                $proc = proc_open([PHP_BINARY,'-r',$build,dirname(__DIR__, 2) . '/vendor/autoload.php',"$dir/tools/studio/Studio.php",$dir], [STDIN,STDOUT,STDERR], $pipes);
                if (proc_close($proc) !== 0) {
                    throw new RuntimeException('Previous generator failed.');
                }
                $module = "$dir/modules/Older";
                file_put_contents("$module/Http/Records.php", "\n// Custom logic\n", FILE_APPEND);
                $custom = hash_file('sha256', "$module/Http/Records.php");
            } else {
                file_put_contents("$dir/tools/studio/index.html", 'previous version');
            }
        }
        if (!$zip->extractTo($dir)) {
            throw new RuntimeException("Studio $step failed.");
        }
        foreach ($hashes as $file => $hash) {
            if (hash_file('sha256', "$dir/$file") !== $hash) {
                throw new RuntimeException("Mismatch in $file");
            }
        }
        $entry = "$dir/tools/studio";
        preg_match_all('~(?:href|src)="/([\w.-]+)"~', file_get_contents("$entry/index.html"), $assets);
        foreach ($assets[1] as $asset) {
            if (!is_file("$entry/$asset") || !str_contains(file_get_contents("$entry/router.php"), "'/$asset'")) {
                throw new RuntimeException("Missing routed asset $asset");
            }
        }
        $check = 'require $argv[1]; require $argv[2]; $studio=new Studio($argv[3]); $studio->handle(["action"=>"list"]); $studio->handle(["action"=>"generate","module"=>"ReleaseCheck","kind"=>"module","crud"=>true,"table"=>"checks","parts"=>["database","templates","http"],"fields"=>[["name"=>"label","type"=>"string","size"=>60]]]);';
        $process = proc_open([PHP_BINARY,'-r',$check,dirname(__DIR__, 2) . '/vendor/autoload.php',"$entry/Studio.php",$dir], [STDIN,STDOUT,STDERR], $pipes);
        if (proc_close($process) !== 0) {
            throw new RuntimeException('Extracted generator failed.');
        }
        echo "Studio $step passed\n";
    }
    $studio = new Studio($dir);
    if (isset($custom)) {
        $config = json_decode(file_get_contents("$module/builder.json"), true, 32, JSON_THROW_ON_ERROR);
        $request = ['action' => 'generate','kind' => 'regenerate','module' => 'Older','fields' => $config['fields'],
            'blueprintHash' => hash_file('sha256', "$module/builder.json")];
        $studio->handle($request + $studio->handle($request));
        if (hash_file('sha256', "$module/Http/Records.php") !== $custom) {
            throw new RuntimeException('Customized source changed.');
        }
        echo "Earlier module upgrade passed\n";
    }
    $design = ['blocks'  => array_fill(0, 60, ['type' => 'Text','text' => 'Example {{name}}'])];
    $times = [];
    for ($i = 0;$i < 40;$i++) {
        $start = hrtime(true);
        $studio->handle(['action' => 'renderDesign','sample' => ['name' => 'Test'],'design' => $design]);
        $times[] = (hrtime(true) - $start) / 1e6;
    }
    sort($times);
    printf("60-layer preview median %.2f ms, p95 %.2f ms, %d files\n", $times[19], $times[37], count($hashes));
    mkdir("$dir/templates/client", 0700, true);
    for ($i = 0;$i < 5000;$i++) {
        mkdir("$dir/modules/Example$i");
        file_put_contents("$dir/modules/Example$i/module.php", "<?php return static function () {};\n");
        file_put_contents("$dir/templates/client/page$i.twig", '<p>Example</p>');
    }
    $start = hrtime(true);
    $index = $studio->handle(['action' => 'index']);
    $catalog = $studio->handle(['action' => 'viewLibrary']);
    if (count($index['catalog']) < 5000 || count($catalog['views']) < 5000) {
        throw new RuntimeException('Incomplete project index.');
    }
    printf("5000 modules and templates indexed in %.1f ms, peak %.1f MB\n", (hrtime(true) - $start) / 1e6, memory_get_peak_usage(true) / 1048576);
} finally {
    $zip->close();
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($dir);
}
