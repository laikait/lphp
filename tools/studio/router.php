<?php

declare(strict_types=1);

$key = getenv('STUDIO_KEY');
$host = getenv('STUDIO_HOST');
if (PHP_SAPI !== 'cli-server' || !$key || !$host || ($_SERVER['HTTP_HOST'] ?? '') !== $host
    || $_SERVER['REMOTE_ADDR'] !== '127.0.0.1') {
    http_response_code(404);
    exit;
}
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'; object-src 'none'");
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cross-Origin-Resource-Policy: same-origin');
$path = $_SERVER['REQUEST_URI'];
$assets = ['/ConfigProject.js'=>'text/javascript','/ConfigPanel.js'=>'text/javascript','/project-center.js'=>'text/javascript','/publishing.js'=>'text/javascript', '/applications.js'=>'text/javascript', '/guidance.js'=>'text/javascript', '/project-tools.js'=>'text/javascript', '/insight.js'=>'text/javascript', '/registry.js'=>'text/javascript', '/workspace.js'=>'text/javascript', '/field-options.js'=>'text/javascript', '/advanced.js'=>'text/javascript', '/canvas-tools.js' => 'text/javascript', '/record-fields.css' => 'text/css', '/builder-tools.js' => 'text/javascript', '/switch.css' => 'text/css', '/amount.js' => 'text/javascript','/visual.js' => 'text/javascript','/designer.js' => 'text/javascript','/editor.bundle.js' => 'text/javascript', '/workbench.js' => 'text/javascript', '/workbench.css' => 'text/css', '/' => 'text/html', '/studio.js' => 'text/javascript', '/studio.css' => 'text/css'];
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($assets[$path])) {
    header("Content-Type: $assets[$path]; charset=utf-8");
    readfile(__DIR__ . ($path === '/' ? '/index.html' : $path));
    exit;
}
header('Content-Type: application/json');
if ($path !== '/api' || $_SERVER['REQUEST_METHOD'] !== 'POST'
    || ($_SERVER['HTTP_ORIGIN'] ?? '') !== "http://$host"
    || !hash_equals($key, $_SERVER['HTTP_X_STUDIO'] ?? '')) {
    http_response_code(403);
    exit('{"error":"Open the full link printed in your terminal."}');
}
$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
require __DIR__ . '/Studio.php';
try {
    $body = file_get_contents('php://input', false, null, 0, 10000001);
    if ($body === false || strlen($body) > 10000000) {
        http_response_code(413);
        exit('{"error":"Studio requests must fit within 10 MB."}');
    }
    $request = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($request) || !is_string($request['action'] ?? null)) {
        throw new InvalidArgumentException('Choose a Studio action.');
    }
    echo json_encode((new Studio($root))->handle($request), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $error) {
    http_response_code(422);
    echo json_encode(['error' => $error->getMessage()]);
}
