<?php

declare(strict_types=1);

/**
 * One API request as seen by a route handler.
 *
 * - path:   the route path, without the gateway prefix (e.g. "/patients/12").
 * - query:  $_GET.
 * - body:   the decoded JSON object, or $_POST for form posts.
 * - params: route placeholders (e.g. {id}), always positive integers.
 * - user:   the authenticated caller (from the Bearer JWT), null on public routes.
 *
 * The tenant is only ever taken from the token (user['tenant_id']), never from the
 * query string or body (CLAUDE.md rule 1).
 */
final class ApiRequest
{
    /** Largest accepted request body: no API call needs more. */
    public const MAX_BODY_BYTES = 1_048_576;

    /** @var array<string, int> */
    private array $params = [];

    /** @var array{id: int, tenant_id: int, username: string, full_name: string, role: string, exp: int}|null */
    private ?array $user = null;

    /**
     * @param array<string, mixed>  $query
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers lower-case header names
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        private readonly array $query = [],
        private readonly array $body = [],
        private readonly array $headers = [],
    ) {
    }

    /**
     * Build the request from PHP's globals.
     *
     * The route path is the request path with the gateway prefix removed, so these all
     * reach the same route:
     *   /api/patients        (routes/server.php, or a web server rewrite to api.php)
     *   /api.php/patients    (public/api.php with PATH_INFO, no rewrite needed)
     *
     * @param list<string> $prefixes gateway prefixes, longest first
     * @throws ApiException 400 / 413 / 415 for a body that cannot be read
     */
    public static function fromGlobals(array $prefixes = ['/api.php', '/api']): self
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $uri    = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path   = rawurldecode((string) (parse_url($uri, PHP_URL_PATH) ?? '/'));

        foreach ($prefixes as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                $path = substr($path, strlen($prefix));
                break;
            }
        }

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (is_string($value) && str_starts_with((string) $key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr((string) $key, 5)))] = $value;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE']) && is_string($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
        }

        $body = in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)
            ? self::readBody($headers['content-type'] ?? '')
            : [];

        return new self($method, self::normalisePath($path), $_GET, $body, $headers);
    }

    /**
     * "/patients/" -> "/patients"; "" -> "/".
     */
    public static function normalisePath(string $path): string
    {
        $path = '/' . trim($path, '/');

        return preg_replace('#/{2,}#', '/', $path) ?? $path;
    }

    /**
     * @return array<string, mixed>
     * @throws ApiException
     */
    private static function readBody(string $contentType): array
    {
        $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($length > self::MAX_BODY_BYTES) {
            throw ApiException::payloadTooLarge();
        }

        $mediaType = strtolower(trim(explode(';', $contentType)[0]));

        if ($mediaType === 'application/x-www-form-urlencoded' || $mediaType === 'multipart/form-data') {
            return $_POST;
        }

        $raw = file_get_contents('php://input', false, null, 0, self::MAX_BODY_BYTES + 1);
        if ($raw === false || trim($raw) === '') {
            return [];
        }
        if (strlen($raw) > self::MAX_BODY_BYTES) {
            throw ApiException::payloadTooLarge();
        }
        if ($mediaType !== 'application/json' && !str_ends_with($mediaType, '+json')) {
            throw ApiException::unsupportedMediaType();
        }

        try {
            $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            throw ApiException::badRequest('Malformed JSON body.');
        }

        if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw ApiException::badRequest('The JSON body must be an object.');
        }

        return $decoded;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /**
     * A query-string value as a string. Missing or non-scalar values (e.g. ?q[]=x) give $default.
     */
    public function query(string $key, string $default = ''): string
    {
        return self::scalarToString($this->query[$key] ?? null) ?? $default;
    }

    /**
     * A body value as a string. JSON numbers / booleans are converted; missing, null,
     * arrays and objects give $default.
     */
    public function input(string $key, string $default = ''): string
    {
        return self::scalarToString($this->body[$key] ?? null) ?? $default;
    }

    /**
     * The whole body, for code that already reads raw form input (e.g. PatientManager).
     *
     * @return array<string, mixed>
     */
    public function body(): array
    {
        return $this->body;
    }

    /**
     * A route placeholder, e.g. {id} in "/patients/{id}".
     */
    public function param(string $name): int
    {
        return $this->params[$name] ?? 0;
    }

    /**
     * @param array<string, int> $params
     */
    public function withParams(array $params): self
    {
        $clone         = clone $this;
        $clone->params = $params;

        return $clone;
    }

    /**
     * @param array{id: int, tenant_id: int, username: string, full_name: string, role: string, exp: int} $user
     */
    public function withUser(array $user): self
    {
        $clone       = clone $this;
        $clone->user = $user;

        return $clone;
    }

    /**
     * The authenticated caller. Only call it from routes marked 'auth' => true.
     *
     * @return array{id: int, tenant_id: int, username: string, full_name: string, role: string, exp: int}
     * @throws ApiException 401 when the route was reached without authentication
     */
    public function user(): array
    {
        if ($this->user === null) {
            throw ApiException::unauthorized();
        }

        return $this->user;
    }

    public function tenantId(): int
    {
        return $this->user()['tenant_id'];
    }

    public function userId(): int
    {
        return $this->user()['id'];
    }

    private static function scalarToString(mixed $value): ?string
    {
        return match (true) {
            is_string($value) => $value,
            is_int($value), is_float($value) => (string) $value,
            is_bool($value) => $value ? '1' : '0',
            default => null,
        };
    }
}
