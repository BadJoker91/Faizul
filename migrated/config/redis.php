<?php

declare(strict_types=1);

/**
 * Redis cache (phpredis / ext-redis) for MedCare CRM.
 *
 * Settings (environment variables; Docker passes them through Apache with PassEnv):
 *   REDIS_HOST      host name; empty = caching disabled (the app runs without Redis)
 *   REDIS_PORT      default 6379
 *   REDIS_USERNAME  optional ACL user (Redis 6+)
 *   REDIS_PASSWORD  optional
 *   REDIS_DB        database index, default 0
 *   REDIS_TLS       "true" to connect over TLS
 *   REDIS_PREFIX    key prefix, default "medcare:"
 *   REDIS_TIMEOUT   connect/read timeout in seconds, default 1.0
 *   CACHE_TTL       default entry lifetime in seconds, default 60
 *
 * Design rules:
 *  - Fail open: if ext-redis is missing or Redis is down, every read is a miss and every
 *    write is skipped. A cache outage never breaks a page.
 *  - Multi-tenant (CLAUDE.md rule 1): every key carries the tenant id, built only through
 *    tenantKey(). Invalidation bumps a per-tenant, per-namespace generation counter, so old
 *    entries are never read again and expire through their TTL.
 *  - PII (CLAUDE.md rule 2): request values (search keywords can be patient names) are
 *    hashed into the key, never stored in it. Errors are logged by class/code only.
 *  - Values are stored as JSON, never with serialize(), so a tampered entry cannot
 *    instantiate PHP objects.
 *  - Circuit breaker "redis" (config/CircuitBreaker.php): after repeated connection or
 *    command failures, requests skip Redis without waiting for REDIS_TIMEOUT, until a
 *    probe request finds it healthy again.
 *
 * Usage:
 *   require_once __DIR__ . '/redis.php';
 *   $cache = redis_cache();             // ?RedisCache, null when disabled
 */

require_once __DIR__ . '/CircuitBreaker.php';

final class RedisCache
{
    private ?Redis $redis = null;
    private bool $failed = false;
    private readonly CircuitBreaker $breaker;

    /**
     * @param array{host: string, port: int, username: string, password: string, db: int,
     *              tls: bool, prefix: string, timeout: float, ttl: int} $config
     */
    public function __construct(private readonly array $config, ?CircuitBreaker $breaker = null)
    {
        $this->breaker = $breaker ?? circuit_breaker('redis');
    }

    /** Build from environment variables; null when REDIS_HOST is empty or ext-redis is missing. */
    public static function fromEnv(): ?self
    {
        $host = self::env('REDIS_HOST', '');
        if ($host === '' || !extension_loaded('redis')) {
            return null;
        }

        return new self([
            'host'     => $host,
            'port'     => (int) self::env('REDIS_PORT', '6379'),
            'username' => self::env('REDIS_USERNAME', ''),
            'password' => self::env('REDIS_PASSWORD', ''),
            'db'       => (int) self::env('REDIS_DB', '0'),
            'tls'      => filter_var(self::env('REDIS_TLS', 'false'), FILTER_VALIDATE_BOOLEAN),
            'prefix'   => self::env('REDIS_PREFIX', 'medcare:'),
            'timeout'  => (float) self::env('REDIS_TIMEOUT', '1.0'),
            'ttl'      => max(1, (int) self::env('CACHE_TTL', '60')),
        ]);
    }

    public function defaultTtl(): int
    {
        return $this->config['ttl'];
    }

    /**
     * Build a tenant-scoped key: "t{tenant}:{namespace}:v{generation}:{sha1(parts)}".
     * Returns null when Redis is unavailable: callers then skip the cache.
     *
     * @param array<int|string, scalar|null> $parts request values that select the entry
     */
    public function tenantKey(int $tenantId, string $namespace, array $parts): ?string
    {
        if ($tenantId <= 0) {
            return null;
        }

        $generation = $this->run(fn (Redis $r): mixed => $r->get($this->generationKey($tenantId, $namespace)));
        if ($generation === null) {
            return null; // Redis unavailable
        }

        $hash = sha1(json_encode($parts, JSON_THROW_ON_ERROR));

        return sprintf('t%d:%s:v%d:%s', $tenantId, $namespace, (int) $generation, $hash);
    }

    /** Invalidate every entry of $namespace for one tenant (e.g. after a write). */
    public function invalidateTenant(int $tenantId, string $namespace): void
    {
        $this->run(fn (Redis $r): mixed => $r->incr($this->generationKey($tenantId, $namespace)));
    }

    /** Decoded value, or null on a miss or when Redis is unavailable. */
    public function get(string $key): mixed
    {
        $raw = $this->run(fn (Redis $r): mixed => $r->get($key));
        if (!is_string($raw)) {
            return null;
        }

        try {
            return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->delete($key);

            return null;
        }
    }

    public function set(string $key, mixed $value, ?int $ttl = null): bool
    {
        try {
            $json = json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        } catch (JsonException) {
            return false;
        }

        return $this->run(fn (Redis $r): mixed => $r->setex($key, $ttl ?? $this->config['ttl'], $json)) === true;
    }

    public function delete(string $key): void
    {
        $this->run(fn (Redis $r): mixed => $r->del($key));
    }

    /**
     * Run $fn against Redis. Returns null (and disables the cache for this request)
     * on any connection or command error; false from Redis (a miss) is passed through.
     *
     * @param callable(Redis): mixed $fn
     */
    private function run(callable $fn): mixed
    {
        $redis = $this->connection();
        if ($redis === null) {
            return null;
        }

        try {
            return $fn($redis);
        } catch (RedisException $e) {
            $this->fail($e);

            return null;
        }
    }

    private function connection(): ?Redis
    {
        if ($this->failed) {
            return null;
        }
        if ($this->redis !== null) {
            return $this->redis;
        }
        if (!$this->breaker->isAvailable()) {
            // Circuit open: treat as a miss without touching the network. Not logged per
            // request; the breaker logs when it opens and closes.
            $this->failed = true;

            return null;
        }

        $c = $this->config;

        try {
            $redis = new Redis();
            $host  = $c['tls'] ? 'tls://' . $c['host'] : $c['host'];
            $redis->connect($host, $c['port'], $c['timeout'], null, 0, $c['timeout']);

            if ($c['password'] !== '') {
                $redis->auth($c['username'] !== '' ? [$c['username'], $c['password']] : $c['password']);
            }
            if ($c['db'] !== 0) {
                $redis->select($c['db']);
            }
            $redis->setOption(Redis::OPT_PREFIX, $c['prefix']);
            $redis->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_NONE);
        } catch (RedisException $e) {
            $this->fail($e);

            return null;
        }

        $this->breaker->recordSuccess();

        return $this->redis = $redis;
    }

    private function generationKey(int $tenantId, string $namespace): string
    {
        return sprintf('t%d:%s:gen', $tenantId, $namespace);
    }

    private function fail(Throwable $e): void
    {
        // Never log the message: it can contain the host, key names or credentials.
        error_log(sprintf('[CACHE ERROR] Redis unavailable (%s, code %s); caching disabled for this request',
            $e::class, (string) $e->getCode()));
        $this->breaker->recordFailure($e);
        $this->failed = true;
        $this->redis  = null;
    }

    private static function env(string $key, string $default): string
    {
        $value = getenv($key);

        return $value === false || $value === '' ? $default : $value;
    }
}

/**
 * Shared cache for this request, or null when caching is disabled.
 */
function redis_cache(): ?RedisCache
{
    static $initialised = false;
    static $cache       = null;

    if (!$initialised) {
        $cache       = RedisCache::fromEnv();
        $initialised = true;
    }

    return $cache;
}
