<?php

declare(strict_types=1);

/**
 * ConnectionFactory: builds PDO connections from migrated/.env with the same
 * settings as config/db.php (pdo_mysql, utf8mb4, exceptions, native prepares),
 * and offers a connection test for both trainee databases.
 *
 * .env keys used: DB_HOST, DB_PORT, DB_USER, DB_PASS, DB_NAME (legacy schema),
 * DB_NAME_MIGRATED (PHP 8 schema). Real environment variables take precedence
 * over values in the file.
 *
 * Usage:
 *   require_once __DIR__ . '/database/ConnectionFactory.php';
 *   $factory = ConnectionFactory::fromEnvFile(__DIR__ . '/.env');
 *   $pdo     = $factory->create();                      // DB_NAME
 *   $pdo     = $factory->create(ConnectionFactory::TARGET_MIGRATED); // DB_NAME_MIGRATED
 *   $result  = $factory->testConnection();              // array, never throws
 *
 * CLI:
 *   php database/ConnectionFactory.php            # tests DB_NAME and DB_NAME_MIGRATED
 *
 * Errors are reported by SQLSTATE only: driver messages and credentials are never
 * printed or logged.
 */
final class ConnectionFactory
{
    public const TARGET_LEGACY   = 'legacy';
    public const TARGET_MIGRATED = 'migrated';

    /** @var array<string, string> */
    private array $config;

    /**
     * @param array<string, string> $config
     */
    public function __construct(array $config)
    {
        foreach (['DB_HOST', 'DB_USER', 'DB_NAME'] as $required) {
            if (($config[$required] ?? '') === '') {
                throw new InvalidArgumentException("Missing required database setting: {$required}");
            }
        }

        if (strtolower($config['DB_USER']) === 'root') {
            throw new InvalidArgumentException('Refusing to connect as root: use the trainee account.');
        }

        $this->config = $config;
    }

    /**
     * Build a factory from a .env file; real environment variables override file values.
     */
    public static function fromEnvFile(string $path): self
    {
        $values = self::parseEnvFile($path);

        foreach (['DB_HOST', 'DB_PORT', 'DB_USER', 'DB_PASS', 'DB_NAME', 'DB_NAME_MIGRATED'] as $key) {
            $env = getenv($key);
            if ($env !== false && $env !== '') {
                $values[$key] = $env;
            }
        }

        return new self($values);
    }

    /**
     * Minimal KEY="value" parser (no dependency on a dotenv package).
     *
     * @return array<string, string>
     */
    public static function parseEnvFile(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new RuntimeException('Environment file not found or not readable: ' . basename($path));
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            throw new RuntimeException('Could not read environment file: ' . basename($path));
        }

        $values = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }

            if (str_starts_with($line, 'export ')) {
                $line = substr($line, 7);
            }

            [$key, $value] = explode('=', $line, 2);
            $key   = trim($key);
            $value = trim($value);

            $len = strlen($value);
            if ($len >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[$len - 1] === $value[0]) {
                $value = substr($value, 1, -1);
            }

            $values[$key] = $value;
        }

        return $values;
    }

    /**
     * Open a new PDO connection to the legacy (DB_NAME) or migrated (DB_NAME_MIGRATED) database.
     *
     * @throws RuntimeException when the connection cannot be opened.
     */
    public function create(string $target = self::TARGET_LEGACY): PDO
    {
        $dbName = $this->databaseName($target);

        $dsn = 'mysql:host=' . $this->config['DB_HOST'] . ';dbname=' . $dbName . ';charset=utf8mb4';
        $port = $this->config['DB_PORT'] ?? '';
        if ($port !== '') {
            $dsn .= ';port=' . $port;
        }

        // Same options as db_pdo() in config/db.php.
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_STRINGIFY_FETCHES  => false,
            PDO::ATTR_PERSISTENT         => false,
            PDO::ATTR_TIMEOUT            => 5,
        ];

        try {
            $pdo = new PDO($dsn, $this->config['DB_USER'], $this->config['DB_PASS'] ?? '', $options);
            // Match the legacy session sql_mode used by config/db.php.
            $pdo->exec("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'");
        } catch (PDOException $e) {
            error_log('[DB ERROR] Connection failed (SQLSTATE ' . (string) $e->getCode() . ')');
            throw new RuntimeException('Database connection failed (SQLSTATE ' . (string) $e->getCode() . ').', 0, $e);
        }

        return $pdo;
    }

    /**
     * Try to connect and run a trivial query. Never throws.
     *
     * @return array{ok: bool, target: string, database: string, server_version: ?string, elapsed_ms: float, error: ?string}
     */
    public function testConnection(string $target = self::TARGET_LEGACY): array
    {
        $start  = microtime(true);
        $result = [
            'ok'             => false,
            'target'         => $target,
            'database'       => '',
            'server_version' => null,
            'elapsed_ms'     => 0.0,
            'error'          => null,
        ];

        try {
            $result['database'] = $this->databaseName($target);
            $pdo = $this->create($target);

            $row = $pdo->query('SELECT 1 AS ok, DATABASE() AS db, VERSION() AS version')->fetch();
            $result['ok']             = isset($row['ok']) && (int) $row['ok'] === 1;
            $result['database']       = (string) ($row['db'] ?? $result['database']);
            $result['server_version'] = isset($row['version']) ? (string) $row['version'] : null;
        } catch (Throwable $e) {
            $previous = $e->getPrevious();
            $result['error'] = $previous instanceof PDOException
                ? 'SQLSTATE ' . (string) $previous->getCode()
                : $e->getMessage();
        }

        $result['elapsed_ms'] = round((microtime(true) - $start) * 1000, 1);

        return $result;
    }

    private function databaseName(string $target): string
    {
        return match ($target) {
            self::TARGET_LEGACY   => $this->config['DB_NAME'],
            self::TARGET_MIGRATED => ($this->config['DB_NAME_MIGRATED'] ?? '') !== ''
                ? $this->config['DB_NAME_MIGRATED']
                : throw new InvalidArgumentException('Missing required database setting: DB_NAME_MIGRATED'),
            default => throw new InvalidArgumentException("Unknown connection target: {$target}"),
        };
    }
}

// CLI entry point: `php database/ConnectionFactory.php` tests both databases.
if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    try {
        $factory = ConnectionFactory::fromEnvFile(dirname(__DIR__) . '/.env');
    } catch (Throwable $e) {
        fwrite(STDERR, 'Config error: ' . $e->getMessage() . PHP_EOL);
        exit(2);
    }

    $allOk = true;
    foreach ([ConnectionFactory::TARGET_LEGACY, ConnectionFactory::TARGET_MIGRATED] as $target) {
        $r = $factory->testConnection($target);
        $allOk = $allOk && $r['ok'];

        printf(
            "[%s] %-8s db=%s version=%s time=%.1fms%s\n",
            $r['ok'] ? 'OK  ' : 'FAIL',
            $r['target'],
            $r['database'] !== '' ? $r['database'] : '-',
            $r['server_version'] ?? '-',
            $r['elapsed_ms'],
            $r['error'] !== null ? ' error=' . $r['error'] : ''
        );
    }

    exit($allOk ? 0 : 1);
}
