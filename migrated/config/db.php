<?php

declare(strict_types=1);

/**
 * Database access layer: PDO (pdo_mysql) for PHP 8.3 and MySQL 5.7 / MariaDB.
 *
 * Replaces the legacy ext/mysql (mysql_*) layer, which was removed in PHP 7.0.
 *
 * Preferred API for new and refactored code (prepared statements only):
 *   db_pdo()                          -> shared PDO connection
 *   db_execute($sql, $params)         -> PDOStatement (throws PDOException)
 *   db_fetch_one($sql, $params)       -> ?array
 *   db_fetch_rows($sql, $params)      -> array<int, array>
 *   db_transaction(callable $fn)      -> mixed (commit on success, rollBack on error)
 *
 * Legacy-compatible shims (same names and call shapes as the old mysql_* layer, so the
 * existing callers keep working until they are moved to prepared statements):
 *   db_connect(), db_query(), db_fetch_all(), db_fetch_assoc(), db_num_rows(),
 *   db_escape(), db_last_insert_id(), db_affected_rows()
 *
 * Resilience:
 *   - DB_CONNECT_TIMEOUT (seconds, default 5, same as ConnectionFactory) bounds how long a
 *     request waits for the cloud database.
 *   - Circuit breaker "database" (config/CircuitBreaker.php) guards opening the connection
 *     only. After repeated connection failures, db_pdo() throws CircuitOpenException (a
 *     RuntimeException with the same message as before) at once, until a probe request
 *     reconnects. Query errors (syntax, constraints) are not counted. Statements and
 *     transactions are never retried, so payment writes stay atomic and are never doubled.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/CircuitBreaker.php';

/**
 * Return the shared PDO connection, creating it on first use.
 *
 * @throws RuntimeException when the connection cannot be opened (CircuitOpenException
 *         when the database circuit is open).
 */
function db_pdo(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $breaker = circuit_breaker('database');
    if (!$breaker->isAvailable()) {
        error_log('[DB ERROR] Connection skipped: database circuit open');
        throw new CircuitOpenException('Database connection failed.');
    }

    $timeout = getenv('DB_CONNECT_TIMEOUT');
    $timeout = $timeout === false || $timeout === '' ? 5 : max(1, (int) $timeout);

    $host = (string) DB_HOST;
    $port = (string) DB_PORT;
    $name = (string) DB_NAME;

    $dsn = 'mysql:host=' . $host . ';dbname=' . $name . ';charset=utf8mb4';
    if ($port !== '') {
        $dsn .= ';port=' . $port;
    }

    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_STRINGIFY_FETCHES  => false,
        PDO::ATTR_PERSISTENT         => false,
        PDO::ATTR_TIMEOUT            => $timeout,
    ];

    try {
        $connection = new PDO($dsn, (string) DB_USER, (string) DB_PASS, $options);
        // Same session sql_mode as the legacy layer, so current queries behave as before
        // (e.g. PatientManager still writes '0000-00-00' dates). Moving to strict mode is
        // a separate change, not part of this compatibility fix.
        $connection->exec("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'");
    } catch (PDOException $e) {
        // Never print driver messages or credentials to the client; log only the error code.
        error_log('[DB ERROR] Connection failed (SQLSTATE ' . (string) $e->getCode() . ')');
        $breaker->recordFailure($e);
        throw new RuntimeException('Database connection failed.', 0, $e);
    }

    $breaker->recordSuccess();

    // Cache only a fully initialised connection, so a failed connect is retried next call.
    return $pdo = $connection;
}

/**
 * Prepare and execute a statement with bound parameters.
 *
 * @param array<int|string, mixed> $params Positional (?) or named (:name) parameters.
 * @throws PDOException on failure.
 */
function db_execute(string $sql, array $params = []): PDOStatement
{
    $stmt = db_pdo()->prepare($sql);

    foreach ($params as $key => $value) {
        $param = is_int($key) ? $key + 1 : (str_starts_with($key, ':') ? $key : ':' . $key);
        $type = match (true) {
            is_int($value)  => PDO::PARAM_INT,
            is_bool($value) => PDO::PARAM_BOOL,
            $value === null => PDO::PARAM_NULL,
            default         => PDO::PARAM_STR,
        };
        $stmt->bindValue($param, $value, $type);
    }

    $stmt->execute();
    db_last_statement($stmt);

    return $stmt;
}

/**
 * @param array<int|string, mixed> $params
 * @return array<string, mixed>|null
 */
function db_fetch_one(string $sql, array $params = []): ?array
{
    $row = db_execute($sql, $params)->fetch();

    return $row === false ? null : $row;
}

/**
 * @param array<int|string, mixed> $params
 * @return array<int, array<string, mixed>>
 */
function db_fetch_rows(string $sql, array $params = []): array
{
    return db_execute($sql, $params)->fetchAll();
}

/**
 * Run $fn inside a transaction: commit if it returns, roll back and rethrow if it throws.
 * Use this for every multi-table write (e.g. payment insert + invoice status update).
 *
 * @template T
 * @param callable(PDO): T $fn
 * @return T
 */
function db_transaction(callable $fn): mixed
{
    $pdo = db_pdo();
    $pdo->beginTransaction();

    try {
        $result = $fn($pdo);
        $pdo->commit();

        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Remember the most recent statement so db_affected_rows() keeps working
 * (PDO reports affected rows per statement, not per connection).
 */
function db_last_statement(?PDOStatement $stmt = null): ?PDOStatement
{
    static $last = null;

    if ($stmt !== null) {
        $last = $stmt;
    }

    return $last;
}

/* ---------------------------------------------------------------------------
 * Legacy-compatible shims
 * ------------------------------------------------------------------------- */

/**
 * @deprecated Use db_pdo().
 */
function db_connect(): PDO
{
    return db_pdo();
}

/**
 * Run a raw SQL string. Returns false on error, like mysql_query() did.
 *
 * @deprecated Interpolated SQL is unsafe: move callers to db_execute() with parameters.
 */
function db_query(string $sql): PDOStatement|false
{
    try {
        $stmt = db_pdo()->query($sql);
        if ($stmt instanceof PDOStatement) {
            db_last_statement($stmt);
        }

        return $stmt;
    } catch (PDOException $e) {
        // The legacy layer logged the full SQL, which can carry patient PII and card data.
        // Log only the error codes and a hash of the statement for correlation.
        $driverCode = isset($e->errorInfo[1]) ? (string) $e->errorInfo[1] : 'n/a';
        error_log(sprintf(
            '[DB ERROR] SQLSTATE %s (driver %s) | sql_sha1=%s',
            (string) $e->getCode(),
            $driverCode,
            sha1($sql)
        ));

        return false;
    }
}

/**
 * @return array<int, array<string, mixed>>
 */
function db_fetch_all(PDOStatement|false|null $result): array
{
    if (!$result instanceof PDOStatement) {
        return [];
    }

    return $result->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Replacement for mysql_fetch_assoc().
 *
 * @return array<string, mixed>|false
 */
function db_fetch_assoc(PDOStatement|false|null $result): array|false
{
    if (!$result instanceof PDOStatement) {
        return false;
    }

    return $result->fetch(PDO::FETCH_ASSOC);
}

/**
 * Replacement for mysql_num_rows(). pdo_mysql buffers results by default, so
 * rowCount() returns the number of rows in a SELECT result.
 */
function db_num_rows(PDOStatement|false|null $result): int
{
    if (!$result instanceof PDOStatement) {
        return 0;
    }

    return $result->rowCount();
}

/**
 * Escape a value for use between single quotes in hand-built SQL, like
 * mysql_real_escape_string() did. PDO::quote() adds the surrounding quotes,
 * so they are stripped here because callers already supply them.
 *
 * @deprecated Escaping is not a substitute for prepared statements: use db_execute().
 */
function db_escape(string|int|float|null $value): string
{
    $quoted = db_pdo()->quote((string) $value);

    return substr($quoted, 1, -1);
}

function db_last_insert_id(): int
{
    return (int) db_pdo()->lastInsertId();
}

/**
 * Rows affected by the most recent statement run through this layer.
 */
function db_affected_rows(): int
{
    $stmt = db_last_statement();

    return $stmt instanceof PDOStatement ? $stmt->rowCount() : 0;
}
