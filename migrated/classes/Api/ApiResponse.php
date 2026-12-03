<?php

declare(strict_types=1);

/**
 * An API response. Success bodies are JSON {"data": ..., "meta": {...}}; errors are
 * {"error": {"code", "message"}} (see ApiException). CSV is used only for report exports.
 *
 * Every response carries headers that keep patient data out of caches and stop browsers
 * from rendering or framing it.
 */
final class ApiResponse
{
    private const SECURITY_HEADERS = [
        'X-Content-Type-Options'  => 'nosniff',
        'X-Frame-Options'         => 'DENY',
        'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'",
        'Referrer-Policy'         => 'no-referrer',
        'Cache-Control'           => 'no-store, max-age=0',
        'Pragma'                  => 'no-cache',
    ];

    /**
     * @param array<string, string> $headers
     */
    private function __construct(
        private int $status,
        private string $body,
        private array $headers,
    ) {
    }

    /**
     * @param array<string, mixed>  $meta
     * @param array<string, string> $headers
     */
    public static function json(mixed $data, int $status = 200, array $meta = [], array $headers = []): self
    {
        $payload = ['data' => $data];
        if ($meta !== []) {
            $payload['meta'] = $meta;
        }

        return self::encode($payload, $status, $headers);
    }

    public static function created(mixed $data, string $location): self
    {
        return self::json($data, 201, [], ['Location' => $location]);
    }

    public static function noContent(): self
    {
        return new self(204, '', []);
    }

    public static function error(ApiException $e): self
    {
        return self::encode(
            ['error' => ['code' => $e->errorCode(), 'message' => $e->getMessage()]],
            $e->status(),
            $e->headers()
        );
    }

    /**
     * @param list<string>       $header
     * @param list<list<scalar>> $rows
     */
    public static function csv(string $filename, array $header, array $rows): self
    {
        $stream = fopen('php://temp', 'r+b');
        if ($stream === false) {
            throw new RuntimeException('Could not open a CSV buffer.');
        }

        fputcsv($stream, $header, ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($stream, array_map(self::csvCell(...), $row), ',', '"', '');
        }
        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) ?? 'export.csv';

        return new self(200, $csv, [
            'Content-Type'        => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $safeName . '"',
        ]);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function body(): string
    {
        return $this->body;
    }

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    public function withHeader(string $name, string $value): self
    {
        $clone                 = clone $this;
        $clone->headers[$name] = $value;

        return $clone;
    }

    /**
     * Send status, headers and body. HEAD requests get headers only.
     */
    public function send(string $method = 'GET'): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach (self::SECURITY_HEADERS + $this->headers as $name => $value) {
                header($name . ': ' . $value);
            }
        }

        if ($method !== 'HEAD' && $this->status !== 204) {
            echo $this->body;
        }
    }

    /**
     * @param array<string, mixed>  $payload
     * @param array<string, string> $headers
     */
    private static function encode(array $payload, int $status, array $headers): self
    {
        $json = json_encode(
            $payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
            | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE
        );

        return new self($status, $json, ['Content-Type' => 'application/json; charset=utf-8'] + $headers);
    }

    /**
     * Stop spreadsheet formula injection: a cell starting with = + - @ (or tab / CR) is
     * prefixed with a quote so Excel / Sheets show it as text.
     */
    private static function csvCell(mixed $value): string
    {
        if (is_float($value)) {
            return number_format($value, 2, '.', '');
        }
        if (is_int($value)) {
            return (string) $value;
        }

        $cell = (string) $value;

        return preg_match('/^[=+\-@\t\r]/', $cell) === 1 ? "'" . $cell : $cell;
    }
}
