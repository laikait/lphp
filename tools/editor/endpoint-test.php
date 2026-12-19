<?php

declare(strict_types=1);

use App\Engine\Auth\Identity;
use App\Engine\Bootstrap\Bootstrap;
use App\Engine\Collaboration\EditorEndpoint;
use App\Engine\Core\ExecutionContext;
use App\Engine\Http\Request;
use App\Engine\Migration\Migrator;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

$app = Bootstrap::create($root, ExecutionContext::cli(['laika']), [
    'app' => ['handle_errors' => false],
    'modules' => ['runtime' => false],
    'localization' => ['store' => 'files'],
    'Collaboration' => ['enabled' => true],
    'database' => ['connections' => ['default' => ['dsn' => 'sqlite:' . $argv[1]]]],
])->boot();
$container = $app->container();
if ($argv[2] === 'setup') {
    $container->get(Migrator::class)->migrate();
    exit;
}
$actor = new Identity($argv[2], $argv[2], ['collaboration.editor']);
$data = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$request = Request::create($argv[3], '/editor/collaboration', [
    $argv[3] === 'POST' ? 'body' : 'query' => $data,
]);
$response = $container->get(EditorEndpoint::class)($request, $actor);
echo json_encode([$response->status(), $response->data()], JSON_THROW_ON_ERROR);
