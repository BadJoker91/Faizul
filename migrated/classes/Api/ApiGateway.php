<?php

declare(strict_types=1);

/**
 * MedCare CRM API gateway.
 *
 * Sits in front of the existing application layer (PatientManager, BillingManager,
 * AppointmentManager, ReportService, config/db.php) and exposes it as a JSON API.
 * The browser pages under public/ are not changed and keep their session + cookie login.
 *
 * Pipeline for every request:
 *   1. Build ApiRequest (path without the /api or /api.php prefix, JSON / form body, 1 MiB max).
 *   2. CORS: only origins listed in API_CORS_ORIGINS get CORS headers; OPTIONS preflight -> 204.
 *   3. Route match (routes/routes.php) -> 404 / 405.
 *   4. Auth middleware: every route needs "Authorization: Bearer <JWT>" (auth_api_user()
 *      in includes/auth.php), except the routes in PUBLIC_ROUTES (login only).
 *   5. Call the handler from routes/api.php and send its JSON.
 *
 * Errors: ApiException -> its status and message. Anything else -> generic 500 / 503;
 * only the exception class, the SQLSTATE and the route name are logged, never SQL,
 * request bodies, tokens or patient data (CLAUDE.md rule 2).
 *
 * Settings (migrated/.env or real environment):
 *   API_CORS_ORIGINS  comma-separated list of allowed browser origins, e.g.
 *                     "https://portal.example.com,http://localhost:5173"; "*" = any origin.
 *                     Empty (default) = no CORS headers (same-origin and server-to-server only).
 *                     Credentials are never allowed: the API uses Bearer tokens, not cookies.
 */
final class ApiGateway
{
    /**
     * The only routes that may be called without a Bearer token. A route is public only
     * when it is listed here AND marked 'auth' => false in routes/routes.php; every other
     * route needs a valid token, whatever the route table says (fail closed).
     */
    private const PUBLIC_ROUTES = ['auth.login'];

    private string $requestId;

    /**
     * @param list<string> $corsOrigins
     */
    public function __construct(
        private readonly ApiRouter $router,
        private readonly array $corsOrigins = [],
    ) {
        $this->requestId = bin2hex(random_bytes(8));
    }

    /**
     * @param list<array<string, mixed>> $apiRoutes the 'api' section of routes/routes.php
     */
    public static function fromRoutes(array $apiRoutes): self
    {
        $origins = array_values(array_filter(array_map(
            static fn (string $o): string => rtrim(trim($o), '/'),
            explode(',', config_env('API_CORS_ORIGINS'))
        ), static fn (string $o): bool => $o !== ''));

        return new self(new ApiRouter($apiRoutes), $origins);
    }

    /**
     * Handle the current HTTP request and send the response.
     */
    public function run(): void
    {
        // Anything a handler or library echoes by mistake must not corrupt the JSON.
        ob_start();

        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

        try {
            $request  = ApiRequest::fromGlobals();
            $response = $this->handle($request);
        } catch (ApiException $e) {
            $response = ApiResponse::error($e);
        } catch (Throwable $e) {
            $response = $this->failure($e, 'request');
        }

        $response = $this->withCors($response, $method);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        $response->withHeader('X-Request-Id', $this->requestId)->send($method);
    }

    /**
     * Route, authenticate and dispatch one request. Never throws.
     */
    public function handle(ApiRequest $request): ApiResponse
    {
        $routeName = 'unmatched';

        try {
            if ($request->method === 'OPTIONS') {
                $allowed = $this->router->allowedMethods($request->path);
                if ($allowed === []) {
                    throw ApiException::notFound('No API route matches this path.');
                }

                return ApiResponse::noContent()->withHeader('Allow', implode(', ', $allowed));
            }

            [$route, $params] = $this->router->match($request->method, $request->path);
            $routeName = $route['name'];
            $request   = $request->withParams($params);

            $isPublic = $route['auth'] === false && in_array($routeName, self::PUBLIC_ROUTES, true);
            if (!$isPublic) {
                $request = $request->withUser($this->authenticate());
            }

            $handler = $route['handler'];
            if (!function_exists($handler)) {
                throw new LogicException('API handler is not defined.');
            }

            $result = $handler($request);

            return $result instanceof ApiResponse ? $result : ApiResponse::json($result);
        } catch (ApiException $e) {
            return ApiResponse::error($e);
        } catch (Throwable $e) {
            return $this->failure($e, $routeName);
        }
    }

    /**
     * Auth middleware: the caller from the Bearer JWT.
     *
     * @return array{id: int, tenant_id: int, username: string, full_name: string, role: string, exp: int}
     * @throws ApiException 401
     */
    private function authenticate(): array
    {
        if (jwt_bearer_token_from_request() === null) {
            throw ApiException::unauthorized('Missing "Authorization: Bearer <token>" header.');
        }

        $user = auth_api_user();
        if ($user === null) {
            throw new ApiException(401, 'invalid_token', 'Invalid or expired token.', [
                'WWW-Authenticate' => 'Bearer realm="medcare-api", error="invalid_token"',
            ]);
        }

        return $user;
    }

    /**
     * Map an unexpected exception to a generic response; log the class / code only.
     */
    private function failure(Throwable $e, string $routeName): ApiResponse
    {
        $detail = $e instanceof PDOException ? ' SQLSTATE ' . (string) $e->getCode() : '';
        error_log(sprintf('[API ERROR] %s route=%s request_id=%s%s', $e::class, $routeName, $this->requestId, $detail));

        if ($e instanceof CircuitOpenException) {
            return ApiResponse::error(ApiException::unavailable());
        }

        return ApiResponse::error(new ApiException(500, 'internal_error', 'Internal server error.'));
    }

    private function withCors(ApiResponse $response, string $method): ApiResponse
    {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
        if (!is_string($origin) || $origin === '' || $this->corsOrigins === []) {
            return $response;
        }

        $allowAny = in_array('*', $this->corsOrigins, true);
        if (!$allowAny && !in_array(rtrim($origin, '/'), $this->corsOrigins, true)) {
            return $response;
        }

        $response = $response
            ->withHeader('Access-Control-Allow-Origin', $allowAny ? '*' : $origin)
            ->withHeader('Vary', 'Origin')
            ->withHeader('Access-Control-Expose-Headers', 'Location, Content-Disposition, X-Request-Id');

        if ($method === 'OPTIONS') {
            $response = $response
                ->withHeader('Access-Control-Allow-Methods', $response->headers()['Allow'] ?? 'GET, POST, OPTIONS')
                ->withHeader('Access-Control-Allow-Headers', 'Authorization, Content-Type')
                ->withHeader('Access-Control-Max-Age', '600');
        }

        return $response;
    }
}
