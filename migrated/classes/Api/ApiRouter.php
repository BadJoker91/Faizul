<?php

declare(strict_types=1);

/**
 * Matches a method + path against the API route table from routes/routes.php.
 *
 * Route definition:
 *   [
 *     'name'    => 'patients.show',          // used in logs
 *     'method'  => 'GET',                    // GET, POST, PUT, PATCH or DELETE
 *     'path'    => '/patients/{id}',      // {name} placeholders match positive integers only
 *     'handler' => 'api_patients_show',      // function in routes/api.php: fn(ApiRequest): ApiResponse|array
 *     'auth'    => true,                     // true = valid Bearer JWT required
 *   ]
 *
 * GET routes also answer HEAD. Unknown path -> 404; known path, other method -> 405.
 */
final class ApiRouter
{
    private const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    /** @var list<array{name: string, method: string, path: string, handler: string, auth: bool, regex: string, params: list<string>}> */
    private array $routes = [];

    /**
     * @param list<array<string, mixed>> $routes
     * @throws InvalidArgumentException on a malformed route definition (a deploy-time error)
     */
    public function __construct(array $routes)
    {
        foreach ($routes as $i => $route) {
            $this->routes[] = self::compile($route, (int) $i);
        }
    }

    /**
     * @return array{0: array{name: string, method: string, path: string, handler: string, auth: bool}, 1: array<string, int>}
     *         the route and its placeholder values
     * @throws ApiException 404 / 405
     */
    public function match(string $method, string $path): array
    {
        $method = $method === 'HEAD' ? 'GET' : $method;
        $allowed = [];

        foreach ($this->routes as $route) {
            $params = self::matchPath($route, $path);
            if ($params === null) {
                continue;
            }
            if ($route['method'] === $method) {
                return [$route, $params];
            }
            $allowed[] = $route['method'];
        }

        if ($allowed === []) {
            throw ApiException::notFound('No API route matches this path.');
        }

        throw ApiException::methodNotAllowed(self::withHeadAndOptions($allowed));
    }

    /**
     * Methods served for a path (for OPTIONS / CORS preflight). Empty when the path is unknown.
     *
     * @return list<string>
     */
    public function allowedMethods(string $path): array
    {
        $allowed = [];
        foreach ($this->routes as $route) {
            if (self::matchPath($route, $path) !== null) {
                $allowed[] = $route['method'];
            }
        }

        return $allowed === [] ? [] : self::withHeadAndOptions($allowed);
    }

    /**
     * Route list without handlers, e.g. for documentation.
     *
     * @return list<array{name: string, method: string, path: string, auth: bool}>
     */
    public function describe(): array
    {
        return array_map(
            static fn (array $r): array => [
                'name'   => $r['name'],
                'method' => $r['method'],
                'path'   => $r['path'],
                'auth'   => $r['auth'],
            ],
            $this->routes
        );
    }

    /**
     * @param array<string, mixed> $route
     * @return array{name: string, method: string, path: string, handler: string, auth: bool, regex: string, params: list<string>}
     */
    private static function compile(array $route, int $index): array
    {
        $method  = strtoupper((string) ($route['method'] ?? ''));
        $path    = (string) ($route['path'] ?? '');
        $handler = $route['handler'] ?? null;

        if (!in_array($method, self::METHODS, true) || !str_starts_with($path, '/') || !is_string($handler) || $handler === '') {
            throw new InvalidArgumentException('Invalid API route definition at index ' . $index . '.');
        }

        $params = [];
        $regex  = preg_replace_callback(
            '/\{([a-z_][a-z0-9_]*)\}|[^{]+/i',
            static function (array $m) use (&$params): string {
                if (($m[1] ?? '') !== '') {
                    $params[] = $m[1];

                    return '(?P<' . $m[1] . '>[1-9][0-9]{0,9})';
                }

                return preg_quote($m[0], '#');
            },
            ApiRequest::normalisePath($path)
        );

        return [
            'name'    => (string) ($route['name'] ?? $method . ' ' . $path),
            'method'  => $method,
            'path'    => $path,
            'handler' => $handler,
            'auth'    => ($route['auth'] ?? true) !== false, // secure by default
            'regex'   => '#^' . $regex . '$#D',
            'params'  => $params,
        ];
    }

    /**
     * @param array{regex: string, params: list<string>} $route
     * @return array<string, int>|null
     */
    private static function matchPath(array $route, string $path): ?array
    {
        if (preg_match($route['regex'], $path, $m) !== 1) {
            return null;
        }

        $params = [];
        foreach ($route['params'] as $name) {
            $value = (int) $m[$name]; // at most 10 digits, so no integer overflow
            if ($value > 2_147_483_647) {
                return null; // larger than a signed INT id column: cannot exist
            }
            $params[$name] = $value;
        }

        return $params;
    }

    /**
     * @param list<string> $methods
     * @return list<string>
     */
    private static function withHeadAndOptions(array $methods): array
    {
        if (in_array('GET', $methods, true)) {
            $methods[] = 'HEAD';
        }
        $methods[] = 'OPTIONS';

        return array_values(array_unique($methods));
    }
}
