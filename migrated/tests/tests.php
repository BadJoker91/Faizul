<?php

declare(strict_types=1);

/**
 * Pre-launch test gate for the MedCare CRM PHP 8.3 target.
 *
 * Runs before the application is served (see `composer start` / `composer test:gate`)
 * and exits non-zero if anything fails, so the code never goes live untested.
 *
 * Stages (stops at the first failing stage):
 *   1. Platform     PHP version and ext-* requirements read from composer.json;
 *                   vendor/ and phpunit.xml(.dist) present.
 *   2. Config       migrated/.env loaded through database/ConnectionFactory.php;
 *                   never root (CLAUDE.md "Database"), DB_NAME_MIGRATED must be an
 *                   isolated medcare_php8_* database (same rule as tests/bootstrap.php).
 *   3. Database     ConnectionFactory::testConnection() on the migrated database
 *                   (required) and on the legacy database (reported, not required);
 *                   the PDO options match CLAUDE.md rule 3 (exceptions, native prepares).
 *   4. Schema       docs/architecture.md boundaries: every tenant-scoped table exists
 *                   and has tenant_id (boundary 1); invoices/payments are InnoDB so the
 *                   payment write can be atomic (boundary 3).
 *   5. Unit         phpunit --testsuite unit         (tests/BaselineInvoiceHelperTest.php, MED-103)
 *   6. Integration  phpunit --testsuite integration  (tests/PatientSearchRegressionTest.php, MED-101)
 *                   with --fail-on-skipped: missing fixtures block the launch instead of
 *                   passing silently.
 *
 * Usage:
 *   composer test:gate                 # gate only
 *   composer start                     # gate, then php -S localhost:8083 -t public
 *   php tests/tests.php                # same as test:gate
 *
 * Exit codes: 0 = all passed, 1 = a test or check failed, 2 = setup/config error.
 *
 * PII / credentials (CLAUDE.md rule 2): this script never prints DB_USER, DB_PASS,
 * DB_HOST or driver messages; database errors are reported by SQLSTATE only. PHPUnit
 * output is passed through unchanged; the suites assert on MRN/status lists only.
 */

// CLI only: never runnable through a web server (Docker mounts the whole project).
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const GATE_EXIT_OK    = 0;
const GATE_EXIT_FAIL  = 1;
const GATE_EXIT_SETUP = 2;

/** Database tables that docs/architecture.md requires to be tenant-scoped. */
const GATE_TENANT_TABLES = ['patients', 'appointments', 'invoices', 'payments', 'audit_logs'];

/** Tables written together by payment recording; transactions need InnoDB. */
const GATE_TRANSACTIONAL_TABLES = ['invoices', 'payments'];

/** PHPUnit suites, in run order (names from phpunit.xml.dist). */
const GATE_SUITES = [
    'unit'        => 'MED-103 invoice baseline (no database)',
    'integration' => 'MED-101 patient search tenant isolation',
];

$root = dirname(__DIR__);

require_once $root . '/database/ConnectionFactory.php';

final class GateFailure extends RuntimeException
{
}

/**
 * Print one stage result line.
 */
function gate_line(string $status, string $stage, string $message): void
{
    printf("[%s] %-11s %s\n", $status, $stage, $message);
}

function gate_fail(string $stage, string $message, int $exitCode = GATE_EXIT_FAIL): never
{
    gate_line('FAIL', $stage, $message);
    throw new GateFailure($message, $exitCode);
}

// ---------------------------------------------------------------------
// 1. Platform: requirements come from composer.json, not hard-coded here.
// ---------------------------------------------------------------------

/**
 * @return array<string, mixed>
 */
function gate_check_platform(string $root): array
{
    $composerFile = $root . '/composer.json';
    $composer = is_readable($composerFile)
        ? json_decode((string) file_get_contents($composerFile), true)
        : null;
    if (!is_array($composer) || !isset($composer['require']) || !is_array($composer['require'])) {
        gate_fail('platform', 'composer.json is missing or has no "require" section.', GATE_EXIT_SETUP);
    }

    // "php": "^8.3" -> minimum 8.3.0 (the caret constraint's lower bound).
    $phpConstraint = (string) ($composer['require']['php'] ?? '');
    if (preg_match('/(\d+)\.(\d+)(?:\.(\d+))?/', $phpConstraint, $m) === 1) {
        $minPhp = sprintf('%d.%d.%d', $m[1], $m[2], $m[3] ?? 0);
        if (version_compare(PHP_VERSION, $minPhp, '<')) {
            gate_fail('platform', "PHP {$minPhp}+ required by composer.json, running " . PHP_VERSION . '.', GATE_EXIT_SETUP);
        }
    }

    $missing = [];
    foreach (array_keys($composer['require']) as $package) {
        if (str_starts_with((string) $package, 'ext-')) {
            $ext = substr((string) $package, 4);
            if (!extension_loaded($ext)) {
                $missing[] = $package;
            }
        }
    }
    if ($missing !== []) {
        gate_fail('platform', 'Missing PHP extensions required by composer.json: ' . implode(', ', $missing) . '.', GATE_EXIT_SETUP);
    }

    if (!is_file($root . '/vendor/autoload.php') || !is_file($root . '/vendor/bin/phpunit')) {
        gate_fail('platform', 'vendor/ is incomplete: run `composer install` first.', GATE_EXIT_SETUP);
    }

    $phpunitConfig = null;
    foreach (['phpunit.xml', 'phpunit.xml.dist'] as $candidate) {
        if (is_file($root . '/' . $candidate)) {
            $phpunitConfig = $root . '/' . $candidate;
            break;
        }
    }
    if ($phpunitConfig === null) {
        gate_fail('platform', 'phpunit.xml / phpunit.xml.dist not found.', GATE_EXIT_SETUP);
    }

    $configXml = (string) file_get_contents($phpunitConfig);
    foreach (array_keys(GATE_SUITES) as $suite) {
        if (!str_contains($configXml, 'name="' . $suite . '"')) {
            gate_fail('platform', basename($phpunitConfig) . " has no \"{$suite}\" testsuite.", GATE_EXIT_SETUP);
        }
    }

    gate_line('OK  ', 'platform', 'PHP ' . PHP_VERSION . ', extensions and vendor/ match composer.json');

    return ['phpunit_config' => $phpunitConfig];
}

// ---------------------------------------------------------------------
// 2. Config: .env through ConnectionFactory (root is refused there).
// ---------------------------------------------------------------------

function gate_load_factory(string $root): ConnectionFactory
{
    try {
        $factory = ConnectionFactory::fromEnvFile($root . '/.env');
        // Same isolation rule as tests/bootstrap.php: read the effective value
        // (real environment variables override .env, as in fromEnvFile()).
        $env = getenv('DB_NAME_MIGRATED');
        $migratedDb = ($env !== false && $env !== '')
            ? $env
            : (ConnectionFactory::parseEnvFile($root . '/.env')['DB_NAME_MIGRATED'] ?? '');
    } catch (InvalidArgumentException | RuntimeException $e) {
        // Messages from ConnectionFactory name the setting only, never its value.
        gate_fail('config', $e->getMessage(), GATE_EXIT_SETUP);
    }

    if (preg_match('/^medcare_php8_[A-Za-z0-9_]+$/', $migratedDb) !== 1) {
        gate_fail('config', 'DB_NAME_MIGRATED must name an isolated medcare_php8_* database.', GATE_EXIT_SETUP);
    }

    gate_line('OK  ', 'config', '.env loaded (non-root account, isolated target ' . $migratedDb . ')');

    return $factory;
}

// ---------------------------------------------------------------------
// 3. Database: connection tests through ConnectionFactory.
// ---------------------------------------------------------------------

function gate_check_database(ConnectionFactory $factory): PDO
{
    $migrated = $factory->testConnection(ConnectionFactory::TARGET_MIGRATED);
    if (!$migrated['ok']) {
        gate_fail('database', 'Migrated database unreachable (' . ($migrated['error'] ?? 'unknown error') . ').');
    }
    if (preg_match('/^medcare_php8_/', $migrated['database']) !== 1) {
        gate_fail('database', 'Connected database is not an isolated medcare_php8_* database.');
    }
    gate_line('OK  ', 'database', sprintf(
        'migrated db=%s version=%s time=%.1fms',
        $migrated['database'],
        $migrated['server_version'] ?? '-',
        $migrated['elapsed_ms'],
    ));

    // The legacy database is not used by the PHP 8.3 app; report it, do not block on it.
    $legacy = $factory->testConnection(ConnectionFactory::TARGET_LEGACY);
    gate_line($legacy['ok'] ? 'OK  ' : 'WARN', 'database', $legacy['ok']
        ? sprintf('legacy   db=%s (informational)', $legacy['database'])
        : 'legacy database unreachable (' . ($legacy['error'] ?? 'unknown error') . '), not required for launch');

    try {
        $pdo = $factory->create(ConnectionFactory::TARGET_MIGRATED);
    } catch (RuntimeException $e) {
        gate_fail('database', $e->getMessage()); // SQLSTATE only
    }

    // CLAUDE.md rule 3: exceptions on error and native (non-emulated) prepares.
    if ((int) $pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
        gate_fail('database', 'PDO is not in ERRMODE_EXCEPTION.');
    }
    if ((bool) $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES) !== false) {
        gate_fail('database', 'PDO::ATTR_EMULATE_PREPARES must be false.');
    }
    gate_line('OK  ', 'database', 'PDO uses exceptions and native prepared statements');

    return $pdo;
}

// ---------------------------------------------------------------------
// 4. Schema: architecture.md compliance boundaries.
// ---------------------------------------------------------------------

function gate_check_schema(PDO $pdo): void
{
    $tables = array_values(array_unique([...GATE_TENANT_TABLES, ...GATE_TRANSACTIONAL_TABLES]));
    $placeholders = implode(', ', array_fill(0, count($tables), '?'));

    try {
        $stmt = $pdo->prepare(
            'SELECT t.TABLE_NAME AS table_name, t.ENGINE AS engine,'
            . ' SUM(c.COLUMN_NAME = \'tenant_id\') AS has_tenant_id'
            . ' FROM information_schema.TABLES t'
            . ' LEFT JOIN information_schema.COLUMNS c'
            . '   ON c.TABLE_SCHEMA = t.TABLE_SCHEMA AND c.TABLE_NAME = t.TABLE_NAME'
            . ' WHERE t.TABLE_SCHEMA = DATABASE() AND t.TABLE_NAME IN (' . $placeholders . ')'
            . ' GROUP BY t.TABLE_NAME, t.ENGINE'
        );
        $stmt->execute($tables);
        $found = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $found[strtolower((string) $row['table_name'])] = $row;
        }
    } catch (PDOException $e) {
        gate_fail('schema', 'Schema inspection failed (SQLSTATE ' . (string) $e->getCode() . ').');
    }

    $missing = array_values(array_diff($tables, array_keys($found)));
    if ($missing !== []) {
        gate_fail('schema', 'Missing tables: ' . implode(', ', $missing)
            . ' (load database/schema_php8_tables.sql and database/seed_php8_tables.sql).');
    }

    $unscoped = array_values(array_filter(
        GATE_TENANT_TABLES,
        static fn (string $t): bool => (int) $found[$t]['has_tenant_id'] < 1,
    ));
    if ($unscoped !== []) {
        gate_fail('schema', 'Tables without tenant_id (multi-tenant isolation): ' . implode(', ', $unscoped) . '.');
    }

    $nonTransactional = array_values(array_filter(
        GATE_TRANSACTIONAL_TABLES,
        static fn (string $t): bool => strtolower((string) $found[$t]['engine']) !== 'innodb',
    ));
    if ($nonTransactional !== []) {
        gate_fail('schema', 'Tables must be InnoDB for atomic payment recording: ' . implode(', ', $nonTransactional) . '.');
    }

    gate_line('OK  ', 'schema', 'tenant_id on ' . implode(', ', GATE_TENANT_TABLES) . '; invoices/payments are InnoDB');
}

// ---------------------------------------------------------------------
// 5-6. PHPUnit suites, run as child processes (no shell involved).
// ---------------------------------------------------------------------

function gate_run_suite(string $root, string $phpunitConfig, string $suite, string $label): void
{
    echo PHP_EOL;
    gate_line('RUN ', $suite, $label);

    $command = [
        PHP_BINARY,
        $root . '/vendor/bin/phpunit',
        '--configuration', $phpunitConfig,
        '--testsuite', $suite,
        '--do-not-cache-result',
        '--fail-on-skipped',
        '--fail-on-incomplete',
    ];

    // Array form of proc_open: arguments are passed directly, never through a shell.
    // The child inherits this process's environment; tests/bootstrap.php loads .env
    // itself and enforces the medcare_php8_* / non-root rules again.
    $process = proc_open($command, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes, $root);
    if (!is_resource($process)) {
        gate_fail($suite, 'Could not start PHPUnit.', GATE_EXIT_SETUP);
    }

    $exitCode = proc_close($process);
    echo PHP_EOL;
    if ($exitCode !== 0) {
        gate_fail($suite, "PHPUnit {$suite} suite failed (exit code {$exitCode}).");
    }
    gate_line('OK  ', $suite, 'PHPUnit ' . $suite . ' suite passed');
}

// ---------------------------------------------------------------------
// Main
// ---------------------------------------------------------------------

$started = microtime(true);
echo 'MedCare CRM pre-launch test gate' . PHP_EOL;
echo str_repeat('-', 60) . PHP_EOL;

try {
    $platform = gate_check_platform($root);
    $factory  = gate_load_factory($root);
    $pdo      = gate_check_database($factory);
    gate_check_schema($pdo);
    $pdo = null; // release before PHPUnit opens its own connections

    foreach (GATE_SUITES as $suite => $label) {
        gate_run_suite($root, $platform['phpunit_config'], $suite, $label);
    }
} catch (GateFailure $e) {
    echo str_repeat('-', 60) . PHP_EOL;
    printf("GATE FAILED after %.1fs: do not launch the application.\n", microtime(true) - $started);
    exit($e->getCode() === GATE_EXIT_SETUP ? GATE_EXIT_SETUP : GATE_EXIT_FAIL);
} catch (Throwable $e) {
    // Unexpected error: report the type only, so no driver message or value can leak.
    echo str_repeat('-', 60) . PHP_EOL;
    printf("GATE FAILED: unexpected %s. Do not launch the application.\n", $e::class);
    exit(GATE_EXIT_SETUP);
}

echo str_repeat('-', 60) . PHP_EOL;
printf("GATE PASSED in %.1fs: application may be launched.\n", microtime(true) - $started);
exit(GATE_EXIT_OK);
