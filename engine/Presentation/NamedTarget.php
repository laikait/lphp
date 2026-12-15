<?php

declare(strict_types=1);

namespace App\Engine\Presentation;

use App\Engine\Routing\Route;
use App\Engine\Routing\Router;
use App\Engine\Routing\RoutingException;

/** Resolve table parameters only after the row's visibility check. */
final class NamedTarget
{
    private readonly Route $route;

    /** @param array<string,string|int|float> $parameters */
    public function __construct(
        private readonly Router $router,
        private readonly string $name,
        private readonly array $parameters,
    ) {
        $this->route = $router->route($name) ?? throw RoutingException::unknownName($name);
    }

    public function method(): string
    {
        return $this->route->method();
    }

    /** @param array<string,mixed>|null $row */
    public function url(?array $row = null): string
    {
        $params = $this->parameters;
        if ($row !== null) {
            // Only declared path parameters may be filled implicitly. Passing
            // the whole row to Router::url would expose it in the query string.
            foreach ($this->route->parameters() as $parameter) {
                $name = $parameter['name'];
                if (!isset($params[$name]) && isset($row[$name])) {
                    $params[$name] = self::column($row, $name);
                }
            }
            foreach ($this->parameters as $name => $value) {
                if (\is_string($value) && \preg_match('/^\{([a-zA-Z_][a-zA-Z0-9_]*)\}$/D', $value, $match)) {
                    $params[$name] = self::column($row, $match[1]);
                }
            }
        }

        return $this->router->url($this->name, $params);
    }

    /** @param array<string,mixed> $row */
    public static function column(array $row, string $name): string
    {
        $value = $row[$name] ?? null;
        if (!\is_scalar($value) || \in_array((string) $value, ['', '.', '..'], true)) {
            throw new \LogicException('An action placeholder needs a non-empty column value.');
        }

        return (string) $value;
    }
}
