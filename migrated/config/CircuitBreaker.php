<?php

declare(strict_types=1);

/**
 * Circuit breaker for MedCare CRM's external dependencies (MySQL, Redis, RabbitMQ).
 *
 * Why: PHP is shared-nothing, so without a breaker every request against a dead dependency
 * waits for the full connect timeout before failing. Under load that ties up every Apache
 * worker and also keeps hammering a cloud database that is trying to recover. The breaker
 * remembers recent failures across requests and fails fast while a dependency is down.
 *
 * States:
 *   closed     normal; calls go through. FAILURE_THRESHOLD failures within FAILURE_WINDOW
 *              seconds open the circuit.
 *   open       calls are refused at once (no network I/O) for COOLDOWN seconds.
 *   half_open  after COOLDOWN, exactly one request (the probe) is let through. Success
 *              closes the circuit, failure re-opens it. If the probe request dies without
 *              reporting, another probe is allowed after PROBE_TIMEOUT seconds.
 *
 * Shared state: one small JSON file per dependency, guarded with flock(), so all PHP
 * workers on a host see the same state. No new extension is needed (composer.json is
 * unchanged).
 *
 * Settings (environment variables; all optional). A dependency-specific variable
 * (e.g. CIRCUIT_REDIS_COOLDOWN) wins over the global one (CIRCUIT_COOLDOWN):
 *   CIRCUIT_STATE_DIR                 default {sys_get_temp_dir()}/medcare-circuit
 *   CIRCUIT_[NAME_]FAILURE_THRESHOLD  default 5
 *   CIRCUIT_[NAME_]FAILURE_WINDOW     seconds, default 60
 *   CIRCUIT_[NAME_]COOLDOWN           seconds, default 30
 *   CIRCUIT_[NAME_]PROBE_TIMEOUT      seconds, default 10
 *
 * Design rules:
 *  - Fail safe: if the state file cannot be read or written, the breaker behaves as
 *    closed (never blocks a dependency because of its own storage problem) and logs once.
 *  - PCI DSS / PII (CLAUDE.md rule 2): state holds only counters and timestamps. Logs carry
 *    the breaker name and exception class, never exception messages, SQL, keys or payloads.
 *  - Multi-tenant (CLAUDE.md rule 1): breakers are per dependency, not per tenant. They store
 *    no tenant data and never change which rows a query can see.
 *  - Database integrity (CLAUDE.md rule 3): guard connection opening only. Never wrap a
 *    single statement inside db_transaction(), and never retry a payment write: it is not
 *    idempotent.
 *
 * Usage:
 *   require_once __DIR__ . '/CircuitBreaker.php';
 *   $breaker = circuit_breaker('redis');
 *   if (!$breaker->isAvailable()) { ... skip or fail fast ... }
 *   try { ...connect...; $breaker->recordSuccess(); }
 *   catch (RedisException $e) { $breaker->recordFailure($e); ... }
 *
 *   // or, for a single self-contained call:
 *   $value = $breaker->call(fn () => $client->fetch(), fn (Throwable $e) => $default);
 */

/**
 * Thrown when a call is refused because its circuit is open. Extends RuntimeException so
 * existing `catch (RuntimeException)` blocks (e.g. around db_pdo()) keep working.
 */
final class CircuitOpenException extends RuntimeException
{
}

final class CircuitBreaker
{
    public const STATE_CLOSED    = 'closed';
    public const STATE_OPEN      = 'open';
    public const STATE_HALF_OPEN = 'half_open';

    /** Names become file names: keep them to a safe, fixed alphabet. */
    private const NAME_PATTERN = '/^[a-z0-9][a-z0-9_.-]{0,63}$/';

    /** @var Closure(): float */
    private readonly Closure $clock;

    private bool $storageBroken = false;

    /**
     * @param Closure(): float|null $clock current time in seconds; injectable for tests
     */
    public function __construct(
        private readonly string $name,
        private readonly string $stateDir,
        private readonly int $failureThreshold = 5,
        private readonly float $failureWindow = 60.0,
        private readonly float $cooldown = 30.0,
        private readonly float $probeTimeout = 10.0,
        ?Closure $clock = null,
    ) {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException('Circuit breaker name must match ' . self::NAME_PATTERN . '.');
        }
        if ($stateDir === '') {
            throw new InvalidArgumentException('Circuit breaker state directory must not be empty.');
        }
        if ($failureThreshold < 1 || $failureWindow <= 0.0 || $cooldown <= 0.0 || $probeTimeout <= 0.0) {
            throw new InvalidArgumentException('Circuit breaker thresholds and durations must be positive.');
        }

        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    /** Build a breaker for $name from the CIRCUIT_* environment variables. */
    public static function fromEnv(string $name): self
    {
        $dir = self::env('CIRCUIT_STATE_DIR', '');
        if ($dir === '') {
            $dir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'medcare-circuit';
        }

        $prefix = strtoupper(str_replace(['.', '-'], '_', $name));

        return new self(
            $name,
            $dir,
            max(1, (int) self::setting($prefix, 'FAILURE_THRESHOLD', '5')),
            max(1.0, (float) self::setting($prefix, 'FAILURE_WINDOW', '60')),
            max(1.0, (float) self::setting($prefix, 'COOLDOWN', '30')),
            max(1.0, (float) self::setting($prefix, 'PROBE_TIMEOUT', '10')),
        );
    }

    public function name(): string
    {
        return $this->name;
    }

    /** Current state (closed, open or half_open), for diagnostics and health pages. */
    public function state(): string
    {
        return ($this->read() ?? self::initialState())['state'];
    }

    /**
     * May the caller use the dependency now? Returns false while the circuit is open.
     * When the cooldown has elapsed, the first caller gets true (it is the probe) and must
     * then report recordSuccess() or recordFailure().
     */
    public function isAvailable(): bool
    {
        $state = $this->read();
        if ($state === null || $state['state'] === self::STATE_CLOSED) {
            return true; // closed, or storage unusable (fail safe)
        }

        // Fast path without an exclusive lock: still cooling down.
        if ($state['state'] === self::STATE_OPEN && $this->now() - $state['opened_at'] < $this->cooldown) {
            return false;
        }

        return $this->transact(function (array $s): array {
            $now = $this->now();

            switch ($s['state']) {
                case self::STATE_CLOSED:
                    return [true, null]; // closed by another worker meanwhile

                case self::STATE_OPEN:
                    if ($now - $s['opened_at'] < $this->cooldown) {
                        return [false, null];
                    }
                    $s['state']            = self::STATE_HALF_OPEN;
                    $s['probe_started_at'] = $now;
                    $this->log('half-open, sending one probe request');

                    return [true, $s];

                default: // half_open
                    if ($now - $s['probe_started_at'] < $this->probeTimeout) {
                        return [false, null]; // a probe is already in flight
                    }
                    // The previous probe never reported (request died): allow a new one.
                    $s['probe_started_at'] = $now;

                    return [true, $s];
            }
        }, true);
    }

    /** Report a successful call: closes a half-open circuit and clears the failure count. */
    public function recordSuccess(): void
    {
        $state = $this->read();
        if ($state === null || ($state['state'] === self::STATE_CLOSED && $state['failures'] === 0)) {
            return; // nothing to change: avoid an exclusive lock on the hot path
        }

        $this->transact(function (array $s): array {
            if ($s['state'] !== self::STATE_CLOSED) {
                $this->log('closed, dependency recovered');
            }

            return [null, self::initialState()];
        }, null);
    }

    /**
     * Report a failed call to the dependency (connection refused, timeout, ...).
     * Do not report application errors such as SQL constraint violations: they say
     * nothing about the dependency's availability.
     */
    public function recordFailure(?Throwable $error = null): void
    {
        $this->transact(function (array $s) use ($error): array {
            $now   = $this->now();
            $cause = $error === null ? 'n/a' : $error::class;

            switch ($s['state']) {
                case self::STATE_OPEN:
                    return [null, null]; // already open

                case self::STATE_HALF_OPEN:
                    $s['state']            = self::STATE_OPEN;
                    $s['opened_at']        = $now;
                    $s['probe_started_at'] = 0.0;
                    $this->log(sprintf('re-opened, probe failed (%s)', $cause));

                    return [null, $s];

                default: // closed
                    if ($s['failures'] === 0 || $now - $s['first_failure_at'] > $this->failureWindow) {
                        $s['failures']         = 1;
                        $s['first_failure_at'] = $now;
                    } else {
                        $s['failures']++;
                    }

                    if ($s['failures'] >= $this->failureThreshold) {
                        $s['state']     = self::STATE_OPEN;
                        $s['opened_at'] = $now;
                        $this->log(sprintf('opened after %d failures in %.0fs (%s); failing fast for %.0fs',
                            $s['failures'], $this->failureWindow, $cause, $this->cooldown));
                    }

                    return [null, $s];
            }
        }, null);
    }

    /**
     * Run $operation through the breaker. Every Throwable from $operation counts as a
     * dependency failure, so wrap only the call to the dependency itself.
     *
     * Without $fallback: throws CircuitOpenException when open and rethrows failures.
     * With $fallback: returns $fallback($error) in both cases instead.
     *
     * @template T
     * @param callable(): T                  $operation
     * @param (callable(Throwable): T)|null  $fallback
     * @return T
     */
    public function call(callable $operation, ?callable $fallback = null): mixed
    {
        if (!$this->isAvailable()) {
            $open = new CircuitOpenException(sprintf('Circuit "%s" is open.', $this->name));
            if ($fallback !== null) {
                return $fallback($open);
            }
            throw $open;
        }

        try {
            $result = $operation();
        } catch (Throwable $e) {
            $this->recordFailure($e);
            if ($fallback !== null) {
                return $fallback($e);
            }
            throw $e;
        }

        $this->recordSuccess();

        return $result;
    }

    /** Force the circuit closed (operator action, tests). */
    public function reset(): void
    {
        $this->transact(static fn (array $s): array => [null, self::initialState()], null);
    }

    /* ------------------------------------------------------------------------
     * Shared state storage
     * ---------------------------------------------------------------------- */

    /**
     * @return array{state: string, failures: int, first_failure_at: float, opened_at: float, probe_started_at: float}
     */
    private static function initialState(): array
    {
        return [
            'state'            => self::STATE_CLOSED,
            'failures'         => 0,
            'first_failure_at' => 0.0,
            'opened_at'        => 0.0,
            'probe_started_at' => 0.0,
        ];
    }

    /**
     * Read the state under a shared lock. Null when storage is unusable.
     *
     * @return array{state: string, failures: int, first_failure_at: float, opened_at: float, probe_started_at: float}|null
     */
    private function read(): ?array
    {
        if ($this->storageBroken) {
            return null;
        }

        $path = $this->path();
        if (!is_file($path)) {
            return self::initialState(); // never failed on this host
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            $this->storageFailed('open');

            return null;
        }

        try {
            if (!flock($handle, LOCK_SH)) {
                $this->storageFailed('lock');

                return null;
            }
            $raw = stream_get_contents($handle);
            flock($handle, LOCK_UN);

            return self::decode($raw);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Read-modify-write the state under an exclusive lock. $fn receives the current state
     * and returns [result, new state or null to leave the file unchanged].
     * Returns $onStorageError when storage is unusable.
     *
     * @param callable(array{state: string, failures: int, first_failure_at: float, opened_at: float, probe_started_at: float}): array{0: mixed, 1: array<string, mixed>|null} $fn
     */
    private function transact(callable $fn, mixed $onStorageError): mixed
    {
        if ($this->storageBroken) {
            return $onStorageError;
        }

        if (!is_dir($this->stateDir) && !@mkdir($this->stateDir, 0700, true) && !is_dir($this->stateDir)) {
            $this->storageFailed('mkdir');

            return $onStorageError;
        }

        $handle = @fopen($this->path(), 'c+b');
        if ($handle === false) {
            $this->storageFailed('open');

            return $onStorageError;
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                $this->storageFailed('lock');

                return $onStorageError;
            }

            $state = self::decode(stream_get_contents($handle));
            [$result, $next] = $fn($state);

            if ($next !== null && $next !== $state) {
                $json = json_encode($next, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
                if (!ftruncate($handle, 0) || !rewind($handle) || fwrite($handle, $json) !== strlen($json)) {
                    $this->storageFailed('write');

                    return $onStorageError;
                }
                fflush($handle);
            }

            return $result;
        } catch (JsonException) {
            $this->storageFailed('encode');

            return $onStorageError;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Parse and normalise stored state; anything unreadable means "closed".
     *
     * @return array{state: string, failures: int, first_failure_at: float, opened_at: float, probe_started_at: float}
     */
    private static function decode(string|false $raw): array
    {
        $default = self::initialState();
        if (!is_string($raw) || $raw === '') {
            return $default;
        }

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return $default;
        }

        $state = $data['state'] ?? null;
        if (!in_array($state, [self::STATE_CLOSED, self::STATE_OPEN, self::STATE_HALF_OPEN], true)) {
            return $default;
        }

        return [
            'state'            => $state,
            'failures'         => max(0, (int) ($data['failures'] ?? 0)),
            'first_failure_at' => (float) ($data['first_failure_at'] ?? 0.0),
            'opened_at'        => (float) ($data['opened_at'] ?? 0.0),
            'probe_started_at' => (float) ($data['probe_started_at'] ?? 0.0),
        ];
    }

    private function path(): string
    {
        return rtrim($this->stateDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $this->name . '.json';
    }

    private function storageFailed(string $operation): void
    {
        if (!$this->storageBroken) {
            // The directory path is configuration, not data, but keep the log minimal anyway.
            error_log(sprintf('[CIRCUIT] %s state storage unusable (%s); breaker disabled for this request',
                $this->name, $operation));
        }
        $this->storageBroken = true;
    }

    private function now(): float
    {
        return ($this->clock)();
    }

    private function log(string $message): void
    {
        error_log(sprintf('[CIRCUIT] %s %s', $this->name, $message));
    }

    private static function setting(string $prefix, string $key, string $default): string
    {
        return self::env("CIRCUIT_{$prefix}_{$key}", self::env("CIRCUIT_{$key}", $default));
    }

    private static function env(string $key, string $default): string
    {
        $value = getenv($key);

        return $value === false || $value === '' ? $default : $value;
    }
}

/**
 * Shared breaker for $name in this request (one instance per dependency).
 */
function circuit_breaker(string $name): CircuitBreaker
{
    /** @var array<string, CircuitBreaker> $breakers */
    static $breakers = [];

    return $breakers[$name] ??= CircuitBreaker::fromEnv($name);
}
