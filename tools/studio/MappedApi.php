<?php

declare(strict_types=1);

final class MappedApi
{
    public static function route(array $input, Changes $changes): array
    {
        $config = json_decode($changes->read('builder.json') ?? '{}', true, 32, JSON_THROW_ON_ERROR);
        $method = strtolower($input['method']);
        $verbs = ['get' => 'view','post' => 'create','put' => 'update'];
        if (empty($config['crud']) || !isset($verbs[$method]) || !in_array($method, $config['methods'] ?? array_keys($verbs), true)) {
            throw new InvalidArgumentException('Choose a record screen with this operation enabled.');
        }
        $map = $input['mapping'];
        $fields = array_column($config['fields'], null, 'name');
        if (!$map || count(array_unique($map)) !== count($map)) {
            throw new InvalidArgumentException('Choose fields with unique JSON names.');
        }
        foreach ($map as $key => $alias) {
            if (!isset($fields[$key]) && !($key === 'id' && $method === 'get') || !preg_match('/^[A-Za-z][A-Za-z0-9_]{0,62}$/D', $alias)) {
                throw new InvalidArgumentException('Choose valid fields and simple JSON names.');
            }
        }
        if ($method !== 'get') {
            foreach ($fields as $key => $field) {
                if (in_array($field['widget'] ?? '', ['file','image'], true) || (($field['editable'] ?? true) && !isset($map[$key]))) {
                    throw new InvalidArgumentException('Map every editable field for writes. File uploads require a multipart route.');
                }
            }
        }
        if ($method !== 'get' && !preg_match('/^[A-Za-z][A-Za-z0-9_]{0,62}$/D', $input['responseKey'] ?? 'id')) {
            throw new InvalidArgumentException('Choose a simple JSON name for the returned ID.');
        }
        $envelope = $input['envelope'] ?? '';
        if ($envelope !== '' && !preg_match('/^[A-Za-z][A-Za-z0-9_]{0,62}$/D', $envelope)) {
            throw new InvalidArgumentException('Choose a simple JSON envelope name.');
        }
        $role = trim($input['accessRole'] ?? '');
        if ($role !== '') {
            new \App\Engine\Auth\Role($role);
        }
        $handler = $input['handler'];
        if (!preg_match('/^[A-Z][A-Za-z0-9]{0,60}$/D', $handler) || $changes->read("Http/$handler.php") !== null) {
            throw new InvalidArgumentException('Choose a new handler class.');
        }
        if (!preg_match('~^/[a-z0-9_-]+(?:/[a-z0-9_-]+)*$~iD', $input['path'])) {
            throw new InvalidArgumentException('Use a static route with an optional id query parameter.');
        }
        return [
            'accessRole' => $role,
            'service' => !empty($input['service']) || !empty($input['transaction']),
            'transaction' => $method !== 'get' && !empty($input['transaction']),
            'kind' => 'route','handler' => $handler, 'method' => strtoupper($method),'module' => $input['module'],'moduleId' => $input['moduleId'],
            'path' => $input['path'],'name' => strtolower($input['moduleId'] . '.' . $handler),'rate' => $input['rate'],
            'envelope' => $envelope, 'auth' => true,'openapi' => true,'permission' => $config['table'] . '.' . (!empty($config['split']) ? $verbs[$method] : 'manage'),
            'responseKey' => $method === 'get' ? 'id' : ($input['responseKey'] ?? 'id'),
            'apply' => $input['apply'] ?? null,
        ];
    }

    // Only offer generated GET contracts. Compare the entire controller and service
    // with the current generator before using them as an in-process data source.
    public static function providers(Changes $changes, string $module, string $id, array $runtime): array
    {
        $config = json_decode($changes->read('builder.json') ?? '{}', true);
        if (empty($config['crud']) || !in_array('get', $config['methods'] ?? ['get'], true)
            || $changes->read('Http/Records.php') === null) {
            return [];
        }
        $permission = $config['table'] . (!empty($config['split']) ? '.view' : '.manage');
        $fields = ['id', ...array_column($config['fields'], 'name')];
        $sources = ['Records' => ['fields'=>$fields, 'permission'=>$permission, 'envelope'=>'', 'rate'=>'']];
        $ns = 'App\\Modules\\' . str_replace('/', '\\', $module);
        foreach ($runtime['routes'] as $route) {
            $handler = $route['handler'];
            if ($route['module'] !== $id || $route['method'] !== 'GET' || !$route['auth']
                || $route['permission'] !== $permission || !preg_match('/^[A-Z][A-Za-z0-9]{0,60}$/D', $handler)
                || $handler === 'Records') {
                continue;
            }
            $http = $changes->read("Http/$handler.php") ?? '';
            $service = str_contains($http, '->listing(');
            $code = $service ? ($changes->read("Services/{$handler}Service.php") ?? '') : $http;
            if (!preg_match('/private const MAP = array \\((.*?)\\);/s', $code, $literal)) {
                continue;
            }
            preg_match_all("/'([a-zA-Z0-9_]+)' => '([a-zA-Z0-9_]+)'/", $literal[1], $pairs);
            $map = array_combine($pairs[1], $pairs[2]);
            if (!$map || array_diff(array_keys($map), $fields)) {
                continue;
            }
            preg_match("/hasRole\\('([^']+)'\\)/", $code, $role);
            preg_match("/new JsonResponse\\(\\['([a-zA-Z0-9_]+)' => array_map/", $code, $key);
            $spec = ['method'=>'GET','handler'=>$handler,'service'=>$service,'accessRole'=>$role[1] ?? '', 'envelope'=>$key[1] ?? ''];
            foreach (self::generate($ns, $spec, $map) as $file => $expected) {
                if ($expected !== $changes->read($file)) {
                    continue 2;
                }
            }
            $sources[$handler] = ['fields'=>array_values($map),'permission'=>$permission,
                'envelope'=>$spec['envelope'],'rate'=>$route['rate'] ?? ''];
        }
        return $sources;
    }

    public static function page(string $ns, string $handler, string $provider, string $reference, array $fields, array $source): string
    {
        return strtr(file_get_contents(__DIR__.'/provider-page.stub'), [
            '{{ns}}'=>$ns,'{{handler}}'=>$handler,'{{provider}}'=>$provider,
            '{{view}}'=>var_export($reference, true),'{{fields}}'=>var_export($fields, true),
            '{{envelope}}'=>var_export($source['envelope'], true),
        ]);
    }

    public static function generate(string $ns, array $route, array $mapping): array
    {
        $handler = $route['handler'];
        $files = ["Http/$handler.php" => self::handler($ns, $route, $mapping)];
        if (!empty($route['service'])) {
            $files["Services/{$handler}Service.php"] = self::handler($ns, $route, $mapping, true);
        }
        return $files;
    }

    public static function handler(string $ns, array $route, array $mapping, bool $service = false): string
    {
        $action = match ($route['method']) {
            'GET' => 'listing','POST' => 'create','PUT' => 'update'
        };
        if (!$service && !empty($route['service'])) {
            return strtr(file_get_contents(__DIR__ . '/api-controller.stub'), ['{{ns}}' => $ns,'{{handler}}' => $route['handler'],'{{action}}' => $action]);
        }
        $role = $route['accessRole'] ?? '';
        $transaction = $service && !empty($route['transaction']);
        return strtr(file_get_contents(__DIR__ . '/mapped-api.stub'), [
            '{{auth}}' => $role === '' ? '' : ', private readonly \App\Engine\Auth\AuthManager $auth',
            '{{guard}}' => $role === '' ? '' : str_replace('{{role}}', var_export($role, true), <<<'PHP'
        $actor = $this->auth->identity();
        if ($actor->isGuest() || !$actor->hasRole({{role}})) {
            return new JsonResponse(['error'=>'Forbidden'], 403);
        }

PHP),
            '{{folder}}' => $service ? 'Services' : 'Http',
            '{{imports}}' => $service ? "use $ns\\Http\\Records;\n" : '',
            '{{connection}}' => $transaction ? ', private readonly \\App\\Engine\\Database\\ConnectionManager $connections' : '',
            '{{wrapper}}' => $transaction ? str_replace('{{action}}', $action, file_get_contents(__DIR__ . '/api-transaction.stub')) : '',
            '{{methodName}}' => $transaction ? 'private function execute' : 'public function ' . ($service ? $action : '__invoke'),
            '{{open}}' => ($route['envelope'] ?? '') === '' ? '' : '[' . var_export($route['envelope'], true) . ' => ',
            '{{close}}' => ($route['envelope'] ?? '') === '' ? '' : ']',
            '{{ns}}' => $ns, '{{method}}' => $route['method'], '{{handler}}' => $route['handler'] . ($service ? 'Service' : ''), '{{map}}' => var_export($mapping, true), '{{responseKey}}' => $route['responseKey'] ?? 'id',
        ]);
    }
}
