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
        $handler = $input['handler'];
        if (!preg_match('/^[A-Z][A-Za-z0-9]{0,60}$/D', $handler) || $changes->read("Http/$handler.php") !== null) {
            throw new InvalidArgumentException('Choose a new handler class.');
        }
        if (!preg_match('~^/[a-z0-9_-]+(?:/[a-z0-9_-]+)*$~iD', $input['path'])) {
            throw new InvalidArgumentException('Use a static route with an optional id query parameter.');
        }
        return [
            'kind' => 'route','handler' => $handler, 'method' => strtoupper($method),'module' => $input['module'],'moduleId' => $input['moduleId'],
            'path' => $input['path'],'name' => strtolower($input['moduleId'] . '.' . $handler),'rate' => $input['rate'],
            'auth' => true,'openapi' => true,'permission' => $config['table'] . '.' . (!empty($config['split']) ? $verbs[$method] : 'manage'),
            'responseKey' => $method === 'get' ? 'id' : ($input['responseKey'] ?? 'id'),
            'apply' => $input['apply'] ?? null,
        ];
    }

    public static function handler(string $ns, array $route, array $mapping): string
    {
        return strtr(file_get_contents(__DIR__ . '/mapped-api.stub'), [
            '{{ns}}' => $ns, '{{method}}' => $route['method'], '{{handler}}' => $route['handler'], '{{map}}' => var_export($mapping, true), '{{responseKey}}' => $route['responseKey'] ?? 'id',
        ]);
    }
}
