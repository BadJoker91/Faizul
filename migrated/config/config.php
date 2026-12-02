<?php

declare(strict_types=1);

/**
 * MedCare CRM - Application configuration (PHP 8.3 target).
 *
 * Ported from the legacy PHP 5.6 config (v5.7.2-legacy). Changes:
 *
 *  - strict_types, __DIR__ instead of dirname(__FILE__), `const` for compile-time values.
 *  - Error reporting: the legacy mask E_ALL ^ E_NOTICE ^ E_DEPRECATED hid exactly the
 *    messages a PHP 8 migration needs to see (many 5.x notices are Warnings in 8.0, and
 *    8.1+ deprecations such as passing null to internal functions). Now E_ALL, always
 *    logged to logs/php_errors.log.
 *  - display_errors was hard-coded to '1', which prints file paths, SQL and patient data
 *    to the browser (CLAUDE.md rule 2). It is now off unless APP_DEBUG=true.
 *  - Settings come from real environment variables (Docker env_file / CI) and fall back to
 *    migrated/.env, so `composer start` (php -S) works without exporting variables.
 *    getenv() returns false for a missing variable; the legacy code defined DB_* as false.
 *    Every value is now a string.
 *  - DB_NAME follows DB_NAME_MIGRATED when it is set, so the PHP 8.3 app uses the isolated
 *    medcare_php8_XX database, the same rule as docker-compose.yml (php83-target) and
 *    tests/bootstrap.php.
 *  - DB_USER=root is refused (CLAUDE.md "Database": never use root).
 *  - LEGACY_CRYPTO_KEY can be set in the environment. The legacy literal is still the
 *    fallback so notes encrypted by the old system stay readable; see the note below.
 *
 * Environment variables:
 *   DB_HOST, DB_PORT (default 3306), DB_USER, DB_PASS, DB_NAME, DB_NAME_MIGRATED
 *   APP_DEBUG          "true" shows PHP errors in the browser (local development only)
 *   LEGACY_CRYPTO_KEY  key for encrypt_note_legacy() (includes/helpers.php)
 */

require_once __DIR__ . '/../database/ConnectionFactory.php';

/**
 * Load migrated/.env into the process environment. Real environment variables win, as in
 * ConnectionFactory::fromEnvFile() and tests/bootstrap.php. A missing file is not an error:
 * Docker and CI pass the variables directly. Values are never printed or logged.
 */
(static function (string $envFile): void {
    if (!is_file($envFile) || !is_readable($envFile)) {
        return;
    }

    foreach (ConnectionFactory::parseEnvFile($envFile) as $key => $value) {
        if (getenv($key) === false) {
            putenv("{$key}={$value}");
            $_ENV[$key] = $value;
        }
    }
})(__DIR__ . '/../.env');

/**
 * Read an environment variable as a string; $default when it is unset or empty.
 */
function config_env(string $key, string $default = ''): string
{
    $value = getenv($key);

    return $value === false || $value === '' ? $default : $value;
}

/* ---------------------------------------------------------------------------
 * Runtime
 * ------------------------------------------------------------------------- */

const APP_NAME    = 'MedCare CRM';
const APP_VERSION = '5.7.2-legacy'; // Product version, not the PHP version.
const TAX_RATE    = 0.09;           // 9% GST (pinned by tests/BaselineInvoiceHelperTest.php)

const LOG_FILE       = __DIR__ . '/../logs/app.log';
const PHP_ERROR_LOG  = __DIR__ . '/../logs/php_errors.log';

define('APP_DEBUG', filter_var(config_env('APP_DEBUG', 'false'), FILTER_VALIDATE_BOOL));

error_reporting(E_ALL);
ini_set('display_errors', APP_DEBUG ? '1' : '0');
ini_set('display_startup_errors', APP_DEBUG ? '1' : '0');
ini_set('log_errors', '1');
ini_set('error_log', PHP_ERROR_LOG);
date_default_timezone_set('Asia/Singapore');

/* ---------------------------------------------------------------------------
 * Database (used by config/db.php)
 * ------------------------------------------------------------------------- */

define('DB_HOST', config_env('DB_HOST'));
define('DB_PORT', config_env('DB_PORT', '3306'));
define('DB_USER', config_env('DB_USER'));
define('DB_PASS', config_env('DB_PASS'));
define('DB_NAME', config_env('DB_NAME_MIGRATED', config_env('DB_NAME')));

if (strtolower(DB_USER) === 'root') {
    // Generic message only: no credentials in output or logs.
    throw new RuntimeException('Refusing to connect as root: use the trainee account.');
}

/* ---------------------------------------------------------------------------
 * Crypto
 * ------------------------------------------------------------------------- */

/*
 * KNOWN WEAKNESS, NOT FIXED HERE: the fallback is the static key from the legacy source,
 * and helpers.php derives the IV from it. The fallback stays so existing ciphertext can
 * be decrypted. Replacing it needs a key rotation and re-encryption of stored notes,
 * which is a separate security change. Set LEGACY_CRYPTO_KEY in the environment to keep
 * the key out of source control for new deployments.
 */
define('LEGACY_CRYPTO_KEY', config_env('LEGACY_CRYPTO_KEY', 'medcare_static_key_2015'));
