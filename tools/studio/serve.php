<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$port = filter_var($argv[1] ?? 8787, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1024, 'max_range' => 65535]]);
if (!$port) {
    exit("Choose a port from 1024 to 65535.\n");
}
$host = "127.0.0.1:$port";
$key = bin2hex(random_bytes(32));
putenv("STUDIO_KEY=$key");
putenv("STUDIO_HOST=$host");
$command = ['-d', 'display_errors=0', '-S', $host, '-t', __DIR__, __DIR__ . '/router.php'];
echo "Open LPHP Studio at http://$host/#$key\nPress Ctrl+C to stop.\n";
if (function_exists('pcntl_exec')) {
    pcntl_exec(PHP_BINARY, $command);
}
exit(proc_close(proc_open([PHP_BINARY, ...$command], [STDIN, STDOUT, STDERR], $pipes)));
