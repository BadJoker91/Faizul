<?php

declare(strict_types=1);

/**
 * RabbitMQ event publisher (ext-amqp) for MedCare CRM.
 *
 * Settings (environment variables; Docker passes them through Apache with PassEnv):
 *   RABBITMQ_HOST      host name; empty = publishing disabled (the app runs without RabbitMQ)
 *   RABBITMQ_PORT      default 5672
 *   RABBITMQ_USER      login
 *   RABBITMQ_PASS      password
 *   RABBITMQ_VHOST     default "/"
 *   RABBITMQ_EXCHANGE  durable topic exchange, default "medcare.events"
 *   RABBITMQ_QUEUE     durable queue bound to the exchange with "#", default "medcare.crm.events"
 *                      (so events are kept even before a consumer exists); empty = no queue
 *   RABBITMQ_TIMEOUT   connect/read/write timeout in seconds, default 2.0
 *
 * Message format: JSON body, content_type application/json, persistent (delivery_mode 2),
 * with a random message_id and the routing key as the message type:
 *   {"event": "payment.recorded", "occurred_at": "2026-12-02T10:00:00+08:00", "data": {...}}
 *
 * Design rules:
 *  - Fail open: if ext-amqp is missing or the broker is down, publish() returns false and
 *    logs the error class only. The database write it follows has already committed.
 *  - Multi-tenant (CLAUDE.md rule 1): every event carries tenant_id.
 *  - PCI DSS / PII (CLAUDE.md rule 2): publish identifiers only. Never card numbers,
 *    national_id, names, contact details or other patient data.
 *  - Circuit breaker "rabbitmq" (config/CircuitBreaker.php): after repeated broker
 *    failures, publish() returns false at once instead of waiting for RABBITMQ_TIMEOUT
 *    after every committed write, until a probe request finds the broker healthy again.
 *    Only AMQP errors count as broker failures; a JSON encoding error does not.
 *
 * Usage:
 *   require_once __DIR__ . '/rabbitmq.php';
 *   $queue = rabbitmq_publisher();      // ?RabbitMqPublisher, null when disabled
 *   $queue?->publish('patient.created', ['tenant_id' => 1, 'patient_id' => 42]);
 */

require_once __DIR__ . '/CircuitBreaker.php';

final class RabbitMqPublisher
{
    private ?AMQPConnection $connection = null;
    private ?AMQPExchange $exchange = null;
    private bool $failed = false;
    private readonly CircuitBreaker $breaker;

    /**
     * @param array{host: string, port: int, user: string, pass: string, vhost: string,
     *              exchange: string, queue: string, timeout: float} $config
     */
    public function __construct(private readonly array $config, ?CircuitBreaker $breaker = null)
    {
        $this->breaker = $breaker ?? circuit_breaker('rabbitmq');
    }

    /** Build from environment variables; null when RABBITMQ_HOST is empty or ext-amqp is missing. */
    public static function fromEnv(): ?self
    {
        $host = self::env('RABBITMQ_HOST', '');
        if ($host === '' || !extension_loaded('amqp')) {
            return null;
        }

        return new self([
            'host'     => $host,
            'port'     => (int) self::env('RABBITMQ_PORT', '5672'),
            'user'     => self::env('RABBITMQ_USER', ''),
            'pass'     => self::env('RABBITMQ_PASS', ''),
            'vhost'    => self::env('RABBITMQ_VHOST', '/'),
            'exchange' => self::env('RABBITMQ_EXCHANGE', 'medcare.events'),
            'queue'    => self::env('RABBITMQ_QUEUE', 'medcare.crm.events'),
            'timeout'  => (float) self::env('RABBITMQ_TIMEOUT', '2.0'),
        ]);
    }

    /**
     * Publish an event. Returns false (never throws) when the broker is unavailable.
     *
     * @param array<string, scalar|null> $data identifiers only, no PII or card data
     */
    public function publish(string $routingKey, array $data): bool
    {
        $exchange = $this->exchange();
        if ($exchange === null) {
            if ($this->breaker->state() === CircuitBreaker::STATE_OPEN) {
                // The event is dropped: log the event name (no payload) so it can be replayed.
                error_log(sprintf('[QUEUE ERROR] RabbitMQ circuit open; event %s not published', $routingKey));
            }

            return false;
        }

        try {
            $body = json_encode([
                'event'       => $routingKey,
                'occurred_at' => date(DATE_ATOM),
                'data'        => $data,
            ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);

            $exchange->publish($body, $routingKey, AMQP_NOPARAM, [
                'content_type'  => 'application/json',
                'delivery_mode' => 2, // persistent
                'message_id'    => bin2hex(random_bytes(16)),
                'timestamp'     => time(),
                'type'          => $routingKey,
                'app_id'        => 'medcare-crm',
            ]);

            return true;
        } catch (AMQPException | JsonException $e) {
            $this->fail($e, $routingKey);

            return false;
        }
    }

    public function close(): void
    {
        try {
            $this->connection?->disconnect();
        } catch (AMQPException) {
            // Already gone; nothing to do.
        }
        $this->connection = null;
        $this->exchange   = null;
    }

    public function __destruct()
    {
        $this->close();
    }

    /** Connect and declare the exchange (and queue) once per request. */
    private function exchange(): ?AMQPExchange
    {
        if ($this->failed) {
            return null;
        }
        if ($this->exchange !== null) {
            return $this->exchange;
        }
        if (!$this->breaker->isAvailable()) {
            $this->failed = true;

            return null;
        }

        $c = $this->config;

        try {
            $connection = new AMQPConnection([
                'host'            => $c['host'],
                'port'            => $c['port'],
                'vhost'           => $c['vhost'],
                'login'           => $c['user'],
                'password'        => $c['pass'],
                'connect_timeout' => $c['timeout'],
                'read_timeout'    => $c['timeout'],
                'write_timeout'   => $c['timeout'],
            ]);
            $connection->connect();

            $channel  = new AMQPChannel($connection);
            $exchange = new AMQPExchange($channel);
            $exchange->setName($c['exchange']);
            $exchange->setType(AMQP_EX_TYPE_TOPIC);
            $exchange->setFlags(AMQP_DURABLE);
            $exchange->declareExchange();

            if ($c['queue'] !== '') {
                $queue = new AMQPQueue($channel);
                $queue->setName($c['queue']);
                $queue->setFlags(AMQP_DURABLE);
                $queue->declareQueue();
                $queue->bind($c['exchange'], '#');
            }
        } catch (AMQPException $e) {
            $this->fail($e, 'connect');

            return null;
        }

        $this->breaker->recordSuccess();
        $this->connection = $connection;

        return $this->exchange = $exchange;
    }

    private function fail(Throwable $e, string $context): void
    {
        // Never log the message or payload: they can contain hosts, credentials or data.
        error_log(sprintf('[QUEUE ERROR] RabbitMQ %s failed (%s, code %s); event not published',
            $context, $e::class, (string) $e->getCode()));
        if ($e instanceof AMQPException) {
            $this->breaker->recordFailure($e); // broker problem, not a payload problem
        }
        $this->failed = true;
        $this->close();
    }

    private static function env(string $key, string $default): string
    {
        $value = getenv($key);

        return $value === false || $value === '' ? $default : $value;
    }
}

/**
 * Shared publisher for this request, or null when publishing is disabled.
 */
function rabbitmq_publisher(): ?RabbitMqPublisher
{
    static $initialised = false;
    static $publisher   = null;

    if (!$initialised) {
        $publisher   = RabbitMqPublisher::fromEnv();
        $initialised = true;
    }

    return $publisher;
}
