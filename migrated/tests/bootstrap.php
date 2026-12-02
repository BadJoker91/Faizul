<?php

declare(strict_types=1);

/**
 * Test bootstrap.
 *
 * 1. Loads migrated/.env into the process environment (values are never printed).
 * 2. Forces DB_NAME to DB_NAME_MIGRATED so config/config.php — which reads
 *    getenv('DB_NAME') at define() time — points at the isolated
 *    medcare_php8_XX database, never at medcare_legacy_XX.
 * 3. Refuses to run against root or any database that is not medcare_php8_*.
 *
 * Must run before vendor/autoload.php can trigger config/config.php.
 */

(static function (): void {
    $envFile = dirname(__DIR__) . '/.env';
    if (is_readable($envFile)) {
        foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = array_map('trim', explode('=', $line, 2));
            if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0]) {
                $value = substr($value, 1, -1);
            }
            // Real environment variables (CI) win over .env.
            if (getenv($key) === false) {
                putenv("{$key}={$value}");
                $_ENV[$key] = $value;
            }
        }
    }

    $migratedDb = getenv('DB_NAME_MIGRATED');
    if ($migratedDb === false || $migratedDb === '') {
        fwrite(STDERR, "DB_NAME_MIGRATED is not set (expected in migrated/.env).\n");
        exit(1);
    }
    if (preg_match('/^medcare_php8_[A-Za-z0-9_]+$/', $migratedDb) !== 1) {
        fwrite(STDERR, "Refusing to run tests: DB_NAME_MIGRATED must be an isolated medcare_php8_* database.\n");
        exit(1);
    }
    if (strtolower((string) getenv('DB_USER')) === 'root') {
        fwrite(STDERR, "Refusing to run tests as root. Use your traineeXX account.\n");
        exit(1);
    }

    // Isolation: everything that reads DB_NAME now sees the PHP 8 database.
    putenv("DB_NAME={$migratedDb}");
    $_ENV['DB_NAME'] = $migratedDb;
})();

require dirname(__DIR__) . '/vendor/autoload.php';
