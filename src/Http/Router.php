<?php

declare(strict_types=1);

namespace Loung360\Http;

final class Router
{
    /** @var array<string,array<int,array{pattern:string,handler:mixed}>> */
    private array $routes = [
        'GET' => [],
        'POST' => [],
    ];

    public function get(string $pattern, mixed $handler): void
    {
        $this->routes['GET'][] = ['pattern' => $pattern, 'handler' => $handler];
    }

    public function post(string $pattern, mixed $handler): void
    {
        $this->routes['POST'][] = ['pattern' => $pattern, 'handler' => $handler];
    }

    public function dispatch(string $method, string $uri): void
    {
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';
        $method = strtoupper($method);

        foreach (($this->routes[$method] ?? []) as $r) {
            $pattern = $r['pattern'];
            $handler = $r['handler'];

            // Exact match fast-path
            if ($pattern === $path) {
                $this->invoke($handler, []);
                return;
            }

            // Regex match for dynamic routes (e.g. /assignments/(?P<run_id>\d+))
            if (str_contains($pattern, '(?P<')) {
                $regex = '#^' . $pattern . '$#';
                $matches = [];
                if (preg_match($regex, $path, $matches) === 1) {
                    // Keep named captures only
                    $params = [];
                    foreach ($matches as $k => $v) {
                        if (is_string($k)) {
                            $params[$k] = $v;
                        }
                    }
                    $this->invoke($handler, $params);
                    return;
                }
            }
        }

        Response::error('NOT_FOUND', 'Route not found', 404, ['path' => $path]);
    }

    /**
     * @param array<string,string> $params
     */
    private function invoke(mixed $handler, array $params): void
    {
        if (is_callable($handler)) {
            $handler($params);
            return;
        }

        if (is_array($handler) && count($handler) === 2 && is_string($handler[0]) && is_string($handler[1])) {
            $class = $handler[0];
            $method = $handler[1];
            $obj = new $class();
            $obj->$method($params);
            return;
        }

        Response::error('INVALID_HANDLER', 'Route handler invalid', 500);
    }
}

