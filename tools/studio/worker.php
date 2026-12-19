<?php

declare(strict_types=1);

use App\Engine\Bootstrap\Bootstrap;
use App\Engine\Core\ExecutionContext;
use App\Engine\Database\ConnectionManager;
use App\Engine\Filter\FilterEngine;
use App\Engine\Hook\HookEngine;
use App\Engine\Http\Request;
use App\Engine\Routing\Router;

if (PHP_SAPI !== 'cli') {
    exit;
}
require getcwd() . '/vendor/autoload.php';
require __DIR__ . '/Explorer.php';
ob_start();
try {
    $input = json_decode(stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR);
    if ($input['action'] === 'request' && !empty($input['debug'])) {
        if (!function_exists('xdebug_connect_to_client') || !xdebug_connect_to_client()) {
            throw new RuntimeException('Start an Xdebug listener on 127.0.0.1 port 9003 and try again.');
        }
    }
    $app = Bootstrap::create(getcwd(), ExecutionContext::http(['REQUEST_TIME_FLOAT' => microtime(true)]), ['app' => ['handle_errors' => false]])->boot();
    $container = $app->container();
    $db = $container->get(ConnectionManager::class);
    switch ($input['action']) {
        case 'previewRename':
        case 'verifyRename':
            require_once __DIR__ . '/RefactorHistory.php';
            $data = RefactorHistory::run($app, $input);
            break;
        case 'workflowRuns':
            $queue = $container->get(\App\Engine\Queue\Queue::class);
            $failed = [];
            $retried = false;
            foreach ($queue->failed() as $job) {
                if (!defined($job->class . '::STUDIO_JOB') || constant($job->class . '::STUDIO_JOB') !== true) continue;
                if (($input['retry'] ?? '') === $job->id && ($input['confirm'] ?? '') === $job->id) {
                    $retried = $queue->retry($job->id);
                    continue;
                }
                $failed[] = ['id'=>$job->id,'job'=>$job->class,'attempts'=>$job->attempts,'queue'=>$job->queue];
            }
            $data = compact('failed','retried');
            break;
        case 'inspect':
            $data = ['php' => PHP_VERSION, 'connections' => $db->names(), 'routes' => [], 'hooks' => [], 'filters' => []];
            $access = $container->get(\App\Engine\Auth\AccessRegistry::class);
            $data['moduleIds'] = $container->get(\App\Engine\Module\ModuleRegistry::class)->ids();
            $data['capabilities'] = array_keys($access->permissions());
            $data['roles'] = array_keys($access->roles());
            $data['grants'] = [];
            $data['declarations'] = [];
            foreach ($access->roles() as $name => $role) {
                $data['grants'][$name] = $access->grantsFor([$name]);
                $data['declarations'][$name] = ['module'=>$role->module,'direct'=>$role->capabilities,'inherits'=>$role->inherits];
            }
            foreach ($container->get(Router::class)->routes() as $route) {
                if (!empty($input['reviewAccess']) && $input['reviewAccess'] === $route->module()) {
                    $required = App\Engine\Auth\AuthGuard::capabilitiesFor($route);
                    $data['routeAccess'][] = [
                        'method'=>$route->method(), 'path'=>$route->path(),
                        'access'=>App\Engine\Auth\AuthGuard::isProtected($route) ? 'Signed in' : 'Guest allowed by route',
                        'requires'=>implode(' + ', $required),
                        'csrf'=>$route->metaValue('csrf') === false ? 'Exempt' : 'Application default',
                        'signed'=>$route->metaValue('signed') === true ? 'Required' : 'No',
                        'rate'=>$route->metaValue('rate_limit') ?? '',
                    ];
                }
                $handler = $route->handler();
                $data['routes'][] = ['handler' => is_string($handler) ? basename(str_replace('\\', '/', $handler)) : 'callable', 'module' => $route->module(), 'method' => $route->method(), 'path' => $route->path(),
                    'name' => $route->routeName(), 'metadata'=>implode(', ',array_keys($route->metadata())), 'permission' => $route->metaValue('can'), 'auth' => (bool) $route->metaValue('auth'),
                    'rate' => $route->metaValue('rate_limit'), 'openapi' => (bool) $route->metaValue('openapi')];
            }
            foreach (['hooks' => HookEngine::class, 'filters' => FilterEngine::class] as $key => $class) {
                $engine = $container->get($class);
                foreach ($engine->names() as $name) {
                    foreach ($engine->listeners($name) as $listener) {
                        $data[$key][] = ['event' => $name] + $listener;
                    }
                }
            }
            // Only expose registered identifiers and lifetimes, never service values.
            $bindings = (new ReflectionProperty($container, 'bindings'))->getValue($container);
            $instances = (new ReflectionProperty($container, 'instances'))->getValue($container);
            $data['services'] = [];
            foreach (array_keys($bindings + $instances) as $name) {
                $data['services'][] = ['service' => $name, 'lifetime' => isset($instances[$name]) ? 'instance' : ($bindings[$name]['shared'] ? 'singleton' : 'transient')];
            }
            break;
        case 'dataView':
            require_once __DIR__.'/DataWorkbench.php';
            $connection=$db->connection();
            $data=isset($input['plan']) ? DataWorkbench::run($connection,$input['plan'], !empty($input['compile'])) : ['tables'=>DataWorkbench::catalog(Explorer::browse($connection,[])['tables'])];
            break;
        case 'database':
            $data = Explorer::browse($db->connection(), $input);
            break;
        case 'request':
            $method = $input['method'];
            $path = $input['path'];
            if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)
                || !preg_match('~^/(?!/)[^\s\\\\]*$~D', $path)) {
                throw new InvalidArgumentException('Use a local route beginning with /.');
            }
            $auth = [];
            $token = $input['bearer'] ?? '';
            if ($token !== '') {
                if (!is_string($token) || strlen($token) > 4096 || !preg_match('~^[a-zA-Z0-9._+/=\-\x7e]+$~D', $token) || !empty($input['debug'])) {
                    throw new InvalidArgumentException('Use a valid local bearer token without debugging.');
                }
                $auth['Authorization'] = 'Bearer ' . $token;
            }
            $queries = [];
            $start = hrtime(true);
            $db->observe(static function ($sql, $ns, $connection, $bindings, $rows) use (&$queries, $start): void {
                $queries[] = ['connection' => $connection, 'sql' => $sql, 'startMs' => round(max(0, hrtime(true) - $start - $ns) / 1e6, 3),
                    'ms' => round($ns / 1e6, 3), 'rows' => $rows];
            });
            $response = $app->handle(Request::create($method, $path, ['headers' => $auth + ['Accept' => !empty($input['html']) ? 'text/html' : 'application/json', 'Content-Type' => 'application/json'],
                'body' => $input['body'] ?? '', 'server' => ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost']]));
            $data = ['status' => $response->status(), 'ms' => round((hrtime(true) - $start) / 1e6, 2),
                'type' => $response->header('Content-Type'), 'body' => substr($response->body(), 0, 200000), 'queries' => $queries];
            break;
        default:
            throw new InvalidArgumentException('Unknown tool.');
    }
    if ($input['action']==='request') $data['peak'] = memory_get_peak_usage(true);
} catch (Throwable $error) {
    $data = !empty($input['html']) && isset($start) ? [
        'exception'=>get_class($error) . ' · ' . $error->getMessage() . ' in ' . basename($error->getFile()) . ':' . $error->getLine(),
        'status'=>500, 'type'=>'text/plain', 'body'=>'', 'ms'=>round((hrtime(true) - $start) / 1e6, 2), 'queries'=>$queries,
    ] : ['error' => $error->getMessage()];
}
ob_end_clean();
echo json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
