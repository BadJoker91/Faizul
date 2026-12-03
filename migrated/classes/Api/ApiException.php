<?php

declare(strict_types=1);

/**
 * An error the API gateway returns to the client as JSON:
 *   {"error": {"code": "<errorCode>", "message": "<message>"}}
 *
 * The message is sent to the client as is, so it must never contain SQL, stack traces,
 * file paths, tokens or patient data (CLAUDE.md rule 2).
 */
final class ApiException extends RuntimeException
{
    /**
     * @param array<string, string> $headers extra response headers (e.g. Allow, WWW-Authenticate)
     */
    public function __construct(
        private readonly int $status,
        private readonly string $errorCode,
        string $message,
        private readonly array $headers = [],
    ) {
        parent::__construct($message, $status);
    }

    public static function badRequest(string $message = 'Bad request.'): self
    {
        return new self(400, 'bad_request', $message);
    }

    public static function unauthorized(string $message = 'Authentication required.'): self
    {
        return new self(401, 'unauthorized', $message, [
            'WWW-Authenticate' => 'Bearer realm="medcare-api"',
        ]);
    }

    public static function notFound(string $message = 'Resource not found.'): self
    {
        return new self(404, 'not_found', $message);
    }

    /**
     * @param list<string> $allowed
     */
    public static function methodNotAllowed(array $allowed): self
    {
        return new self(405, 'method_not_allowed', 'Method not allowed.', [
            'Allow' => implode(', ', $allowed),
        ]);
    }

    public static function payloadTooLarge(): self
    {
        return new self(413, 'payload_too_large', 'Request body is too large.');
    }

    public static function unsupportedMediaType(): self
    {
        return new self(415, 'unsupported_media_type', 'Send the body as application/json or application/x-www-form-urlencoded.');
    }

    public static function unprocessable(string $message): self
    {
        return new self(422, 'validation_failed', $message);
    }

    public static function unavailable(): self
    {
        return new self(503, 'service_unavailable', 'Service temporarily unavailable. Please retry later.', [
            'Retry-After' => '30',
        ]);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->headers;
    }
}
