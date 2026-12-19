<?php

declare(strict_types=1);

require dirname(__DIR__, 3) . '/vendor/autoload.php';
require dirname(__DIR__) . '/ConfigManager.php';

$root = sys_get_temp_dir() . '/studio-driver-' . bin2hex(random_bytes(10));
mkdir("$root/config", 0700, true);
$file = "$root/config/database.php";
try {
    foreach (array_slice($argv, 1) ?: ['mysql', 'pgsql', 'sqlsrv'] as $driver) {
        if (!in_array($driver, ['mysql', 'pgsql', 'sqlsrv'], true)) {
            throw new RuntimeException('Specify a test driver.');
        }
        $prefix = 'DB_TEST_' . strtoupper($driver);
        $dsn = getenv($prefix . '_DSN');
        if (!$dsn || !str_starts_with($dsn, $driver . ':')) {
            throw new RuntimeException("Set {$prefix}_DSN for the test server.");
        }
        $config = ['connections' => ['fixture' => [
            'dsn' => $dsn,
            'username' => getenv($prefix . '_USERNAME') ?: '',
            'password' => getenv($prefix . '_PASSWORD') ?: '',
        ]]];
        $source = '<?php return ' . var_export($config, true) . ';';
        file_put_contents($file, $source);
        $manager = new ConfigManager();
        $result = $manager->handle($root, [
            'operation' => 'probe', 'connection' => 'fixture', 'revision' => hash('sha256', $source),
        ]);
        if ($result['driver'] !== $driver || !is_numeric($result['ms']) || count($result) !== 2
            || file_get_contents($file) !== $source) {
            throw new RuntimeException("Invalid $driver probe response.");
        }
        echo "$driver configuration probe passed\n";
    }
} finally {
    if (is_file($file)) {
        unlink($file);
    }
    rmdir("$root/config");
    rmdir($root);
}
