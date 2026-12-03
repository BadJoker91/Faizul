# MedCare CRM - Architecture Notes

## Overview
MedCare CRM (product version `APP_VERSION = '5.7.2-legacy'`) is a multi-tenant clinic management application.
It was built on **PHP 5.6** and **MySQL 5.7** (legacy source: `legacy-project/training/`) and is being migrated in `migrated/` to **PHP 8.3** with `declare(strict_types=1);` and **PDO**.
Each clinic is isolated by a `tenant_id` stored in `$_SESSION['tenant_id']` at login.

`APP_VERSION` is the product version, not the PHP version.

## Platform & Dependencies (`composer.json`)
- Package `medcare/crm`; requires `php ^8.3` (platform pinned to `8.3.0`), `ext-json`, `ext-openssl`, `ext-pdo`, `ext-pdo_mysql`.
- Optional extensions (`suggest`); the app runs without them:
  - `ext-redis` — caches patient and invoice lists (`config/redis.php`).
  - `ext-amqp` — publishes domain events to RabbitMQ (`config/rabbitmq.php`).
- Autoload: classmap over `classes/`. Dev: `phpunit/phpunit ^12.5`, tests under the `MedCare\Tests\` namespace (`tests/`).

## Entry Points (`public/`)
- `public/index.php` — Session login/logout and main menu.
- `public/patients.php` — Patient directory, search, and inline patient creation.
- `public/appointments.php` — Appointment listing and scheduling.
- `public/billing.php` — Invoice list, total preview, and payment recording.
- `public/reports.php` — Clinic revenue and doctor utilization report with CSV export.

## Core Layers
- `config/config.php` — Loads `migrated/.env` (real environment variables win), global constants and runtime settings. See [Configuration](#configuration-configconfigphp).
- `config/db.php` — PDO data-access layer with prepared statements, transactions and legacy-compatible shims. See [Database Access](#database-access-configdbphp).
- `config/CircuitBreaker.php` — File-backed circuit breaker for MySQL, Redis and RabbitMQ. See [Resilience](#resilience-configcircuitbreakerphp).
- `config/redis.php` — Optional tenant-scoped Redis cache (`RedisCache`, `redis_cache()`).
- `config/rabbitmq.php` — Optional RabbitMQ event publisher (`RabbitMqPublisher`, `rabbitmq_publisher()`).
- `database/ConnectionFactory.php` — `.env` parsing (`ConnectionFactory::parseEnvFile()`), used by `config/config.php`.
- `includes/auth.php` — Session guard, authentication, `current_tenant_id()`.
- `includes/helpers.php` — Input sanitization, validation, invoice math, legacy note encryption (`encrypt_note_legacy()`), file logging.
- `classes/PatientManager.php` — Patient search, lookup, and creation.
- `classes/BillingManager.php` — Invoice listing and payment recording.

## Configuration (`config/config.php`)
- Settings come from real environment variables (Docker `env_file` / CI) and fall back to `migrated/.env`, so `composer start` works without exporting variables. Values are never printed or logged. `config_env($key, $default)` reads them as strings.
- Constants: `APP_NAME`, `APP_VERSION`, `TAX_RATE = 0.09` (9% GST, pinned by `tests/BaselineInvoiceHelperTest.php`), `LOG_FILE` (`logs/app.log`), `PHP_ERROR_LOG` (`logs/php_errors.log`), `APP_DEBUG`.
- Errors: `error_reporting(E_ALL)`, always logged to `logs/php_errors.log`. `display_errors` is off unless `APP_DEBUG=true` (local development only), so paths, SQL and patient data never reach the browser.
- Timezone: `Asia/Singapore`.
- Database constants: `DB_HOST`, `DB_PORT` (default `3306`), `DB_USER`, `DB_PASS`, `DB_NAME`. `DB_NAME` uses `DB_NAME_MIGRATED` when set, so the PHP 8.3 app uses the isolated `medcare_php8_XX` database.
- `DB_USER=root` is refused with a generic `RuntimeException` (trainees use `traineeXX`).
- `LEGACY_CRYPTO_KEY` — key for `encrypt_note_legacy()`. **Known weakness:** it falls back to the static legacy key so old ciphertext stays readable; replacing it needs a key rotation and re-encryption of stored notes (separate security change).

## Database Access (`config/db.php`)
- Replaces the legacy `mysql_*` layer (removed in PHP 7.0).
- Preferred API (prepared statements only):
  - `db_pdo()` — shared PDO connection.
  - `db_execute($sql, $params)` — `PDOStatement`, binds int / bool / null / string types; throws `PDOException`.
  - `db_fetch_one()` / `db_fetch_rows()`.
  - `db_transaction(callable $fn)` — commit on success, `rollBack` and rethrow on error. Use for every multi-table write.
- PDO options: `ERRMODE_EXCEPTION`, `FETCH_ASSOC`, `ATTR_EMULATE_PREPARES => false`, `ATTR_STRINGIFY_FETCHES => false`, non-persistent, `ATTR_TIMEOUT = DB_CONNECT_TIMEOUT` (default 5 s). Charset `utf8mb4`.
- Session `sql_mode = 'NO_ENGINE_SUBSTITUTION'` (same as legacy, e.g. `PatientManager` still writes `'0000-00-00'` dates). Moving to strict mode is a separate change.
- Legacy-compatible shims, kept until callers move to prepared statements: `db_connect()`, `db_query()`, `db_fetch_all()`, `db_fetch_assoc()`, `db_num_rows()`, `db_escape()`, `db_last_insert_id()`, `db_affected_rows()`. `db_query()` and `db_escape()` are deprecated (interpolated SQL is unsafe).
- Logging: connection errors log only the SQLSTATE; `db_query()` errors log SQLSTATE, driver code and a `sha1` of the SQL — never the SQL itself, driver messages or credentials.

## Resilience (`config/CircuitBreaker.php`)
- File-backed circuit breaker, one JSON state file per dependency guarded with `flock()`, shared by all PHP workers on a host. No extra extension needed.
- States: **closed** (normal) → **open** after `FAILURE_THRESHOLD` failures within `FAILURE_WINDOW` seconds; calls refused without network I/O for `COOLDOWN` seconds → **half_open**: exactly one probe request; success closes, failure re-opens. A probe that never reports is replaced after `PROBE_TIMEOUT`.
- API: `circuit_breaker($name)` (one instance per dependency per request), `isAvailable()`, `recordSuccess()`, `recordFailure()`, `call($operation, $fallback)`, `state()`, `reset()`. `CircuitOpenException` extends `RuntimeException`, so existing `catch (RuntimeException)` blocks keep working.
- Settings (environment, all optional; a dependency-specific variable such as `CIRCUIT_REDIS_COOLDOWN` wins over the global one):

  | Variable | Default |
  |---|---|
  | `CIRCUIT_STATE_DIR` | `{sys_get_temp_dir()}/medcare-circuit` |
  | `CIRCUIT_[NAME_]FAILURE_THRESHOLD` | 5 |
  | `CIRCUIT_[NAME_]FAILURE_WINDOW` | 60 s |
  | `CIRCUIT_[NAME_]COOLDOWN` | 30 s |
  | `CIRCUIT_[NAME_]PROBE_TIMEOUT` | 10 s |

- Fail safe: if the state file cannot be read or written, the breaker behaves as closed and logs once.
- Breakers in use:
  - `database` (`config/db.php`) — guards **opening the PDO connection only**. While open, `db_pdo()` throws `CircuitOpenException('Database connection failed.')` at once. Query errors (syntax, constraints) are not counted. Statements and transactions are never retried, so payment writes stay atomic and are never doubled.
  - `redis` (`config/redis.php`) — connection and command failures; while open, the cache is skipped (every read is a miss) without waiting for `REDIS_TIMEOUT`.
  - `rabbitmq` (`config/rabbitmq.php`) — AMQP errors only (not JSON encoding errors); while open, `publish()` returns `false` at once and logs the dropped event name (no payload).
- Breaker state and logs hold only counters, timestamps, breaker names and exception classes — no tenant data, PII or card data. Breakers are per dependency, not per tenant.

## Redis Cache (`config/redis.php`, optional)
- Enabled only when `REDIS_HOST` is set and `ext-redis` is loaded; `redis_cache()` returns `null` otherwise.
- Settings: `REDIS_HOST`, `REDIS_PORT` (6379), `REDIS_USERNAME`, `REDIS_PASSWORD`, `REDIS_DB` (0), `REDIS_TLS`, `REDIS_PREFIX` (`medcare:`), `REDIS_TIMEOUT` (1.0 s), `CACHE_TTL` (60 s).
- Fail open: a Redis outage never breaks a page.
- Tenant isolation: keys are built only through `tenantKey()` as `t{tenant}:{namespace}:v{generation}:{sha1(parts)}`. `invalidateTenant()` bumps a per-tenant, per-namespace generation counter; old entries expire through their TTL.
- PII: request values (e.g. search keywords that may be patient names) are hashed into the key, never stored in it. Values are JSON, never `serialize()`. Errors are logged by class/code only.

## Event Publishing (`config/rabbitmq.php`, optional)
- Enabled only when `RABBITMQ_HOST` is set and `ext-amqp` is loaded; `rabbitmq_publisher()` returns `null` otherwise.
- Settings: `RABBITMQ_HOST`, `RABBITMQ_PORT` (5672), `RABBITMQ_USER`, `RABBITMQ_PASS`, `RABBITMQ_VHOST` (`/`), `RABBITMQ_EXCHANGE` (durable topic, `medcare.events`), `RABBITMQ_QUEUE` (durable, bound with `#`, `medcare.crm.events`; empty = no queue), `RABBITMQ_TIMEOUT` (2.0 s).
- Message: persistent JSON `{"event", "occurred_at", "data"}`, random `message_id`, routing key as `type`, `app_id = medcare-crm`.
- Fail open: `publish()` never throws; it returns `false` if the broker is down. The database write it follows has already committed.
- Every event carries `tenant_id`; payloads hold identifiers only — never card numbers, `national_id`, names, contact details or other patient data.

## API Gateway (`public/api.php`, `routes/`)
A JSON API in front of the same application layer the pages use. The pages in `public/` are unchanged and keep their session + JWT-cookie login.

- `routes/routes.php` — the single route table: `web` (the pages above, listed for reference; served directly by PHP, unchanged) and `api` (gateway routes).
- `routes/api.php` — handlers that link each API route to `PatientManager`, `BillingManager`, `AppointmentManager`, `ReportService`, `calculate_invoice_total()` and `includes/auth.php`. No SQL of their own.
- `classes/Api/` — `ApiGateway` (CORS, Bearer-JWT middleware, error mapping), `ApiRouter`, `ApiRequest`, `ApiResponse`, `ApiException`.
- `classes/AppointmentManager.php`, `classes/ReportService.php` — the SQL of `appointments.php` / `reports.php` as classes for the API (the pages still use their inline copy).
- `routes/server.php` — router for `composer start:api`: `/api/*` → gateway; every other request is left to PHP exactly as with `composer start`.

URLs: `/api/...` (`composer start:api`, or a web-server rewrite of `/api/*` to `public/api.php`) or `/api.php/...` (no rewrite).

| Method | Path | Auth | Backed by |
|---|---|---|---|
| GET | `/api/health` | public | — |
| POST | `/api/auth/login` | public | `auth_api_login()` |
| GET | `/api/auth/me` | JWT | token claims + `users` |
| POST | `/api/auth/refresh` | JWT | `jwt_issue_for_user()` |
| GET | `/api/patients?q=&status=` | JWT | `PatientManager::searchPatients()` |
| POST | `/api/patients` | JWT | `PatientManager::createPatient()` |
| GET | `/api/patients/{id}` | JWT | `PatientManager::getPatientById()` (national_id, policy no. masked) |
| GET | `/api/appointments?status=` | JWT | `AppointmentManager::listAppointments()` |
| POST | `/api/appointments` | JWT | `AppointmentManager::schedule()` |
| GET | `/api/invoices?status=` | JWT | `BillingManager::listInvoices()` |
| POST | `/api/invoices/preview-total` | JWT | `calculate_invoice_total()` |
| POST | `/api/invoices/{id}/payments` | JWT | `BillingManager::recordPayment()` (card reduced to last 4) |
| GET | `/api/reports/revenue?from=&to=&format=json\|csv` | JWT | `ReportService::revenueByDoctor()` |

Security:
- Login returns `{"data": {"access_token", "token_type": "Bearer", "expires_in", ...}}`. Every other non-public route needs `Authorization: Bearer <token>`. The API never reads the cookie (no CSRF) and never starts a session (`MEDCARE_STATELESS`).
- Each call re-checks the account (`id` + `tenant_id`, `is_active = 1`); the tenant always comes from the token.
- Errors are `{"error": {"code", "message"}}` with generic 500/503 text; logs hold the exception class, SQLSTATE, route name and `X-Request-Id` only.
- Responses are `Cache-Control: no-store`, `nosniff`, `frame-ancestors 'none'`. Bodies are capped at 1 MiB.
- `API_CORS_ORIGINS` (comma-separated, optional) enables CORS for listed browser origins; credentials are never allowed.

## Critical Compliance & Security Boundaries
1. **Multi-Tenant Isolation**: Every query on `patients`, `appointments`, `invoices`, `payments`, and `audit_logs` MUST scope strictly to the authenticated `tenant_id`, with proper parentheses around `OR` conditions. Cache keys and events are tenant-scoped as well.
2. **PCI DSS & PII**: Patient `national_id`, DOB, clinical notes, and payment card details MUST NEVER be logged in plain text or pasted into external AI prompts, embeddings, test outputs or chat logs. Logger calls that dump raw payloads must be fixed.
3. **Database Integrity**: Use PDO prepared statements (`ATTR_EMULATE_PREPARES => false`). Payment recording (`payments` insert + `invoices` update) and every other multi-table write must be atomic (`db_transaction()`).
4. **Database Accounts**: Each trainee uses `traineeXX` with `medcare_legacy_XX` (legacy) and `medcare_php8_XX` (target). Never `root`.

## Run & Test
```
composer start             # php -S localhost:8083 -t public (frontend, unchanged; API at /api.php/...)
composer start:api         # same, plus the /api/... gateway URLs (routes/server.php)
composer test:gate         # gate only: platform, .env, DB connection, schema, unit + integration suites; exit 0 = safe to launch
composer test              # phpunit
composer test:unit         # phpunit --testsuite unit
composer test:integration  # phpunit --testsuite integration
```
