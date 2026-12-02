<?php

declare(strict_types=1);

namespace MedCare\Tests;

use CircuitBreaker;
use CircuitOpenException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__) . '/config/CircuitBreaker.php';

/**
 * Unit tests for config/CircuitBreaker.php: state machine and shared file state.
 *
 * Uses a fake clock and a private temp directory; touches no database, Redis or
 * RabbitMQ. Breaker log lines are redirected to a temp file so the output stays clean.
 */
#[Group('unit')]
final class CircuitBreakerTest extends TestCase
{
    private string $dir;
    private float $now = 1_000_000.0;
    private string|false $previousErrorLog = false;
    private string $logFile;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/medcare-circuit-test-' . bin2hex(random_bytes(6));
        $this->logFile = $this->dir . '.log';
        $this->previousErrorLog = ini_set('error_log', $this->logFile);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousErrorLog === false ? '' : $this->previousErrorLog);
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
        if (is_file($this->logFile)) {
            unlink($this->logFile);
        }
    }

    private function breaker(string $dir = ''): CircuitBreaker
    {
        return new CircuitBreaker(
            name: 'test-dep',
            stateDir: $dir !== '' ? $dir : $this->dir,
            failureThreshold: 3,
            failureWindow: 60.0,
            cooldown: 30.0,
            probeTimeout: 10.0,
            clock: fn (): float => $this->now,
        );
    }

    public function testStartsClosedAndAvailable(): void
    {
        $breaker = $this->breaker();

        self::assertSame(CircuitBreaker::STATE_CLOSED, $breaker->state());
        self::assertTrue($breaker->isAvailable());
    }

    public function testOpensAfterThresholdFailuresWithinWindow(): void
    {
        $breaker = $this->breaker();

        $breaker->recordFailure(new RuntimeException('x'));
        $breaker->recordFailure(new RuntimeException('x'));
        self::assertTrue($breaker->isAvailable(), 'below threshold stays closed');

        $breaker->recordFailure(new RuntimeException('x'));
        self::assertSame(CircuitBreaker::STATE_OPEN, $breaker->state());
        self::assertFalse($breaker->isAvailable());
    }

    public function testFailuresOutsideWindowDoNotAccumulate(): void
    {
        $breaker = $this->breaker();

        $breaker->recordFailure();
        $breaker->recordFailure();
        $this->now += 61.0;
        $breaker->recordFailure();

        self::assertSame(CircuitBreaker::STATE_CLOSED, $breaker->state());
    }

    public function testSuccessClearsFailureCount(): void
    {
        $breaker = $this->breaker();

        $breaker->recordFailure();
        $breaker->recordFailure();
        $breaker->recordSuccess();
        $breaker->recordFailure();
        $breaker->recordFailure();

        self::assertSame(CircuitBreaker::STATE_CLOSED, $breaker->state());
    }

    public function testStateIsSharedAcrossInstances(): void
    {
        $first = $this->breaker();
        for ($i = 0; $i < 3; $i++) {
            $first->recordFailure();
        }

        // A second instance stands in for another PHP worker / request.
        self::assertFalse($this->breaker()->isAvailable());
    }

    public function testAllowsExactlyOneProbeAfterCooldown(): void
    {
        $this->openCircuit();
        $this->now += 31.0;

        self::assertTrue($this->breaker()->isAvailable(), 'first caller is the probe');
        self::assertSame(CircuitBreaker::STATE_HALF_OPEN, $this->breaker()->state());
        self::assertFalse($this->breaker()->isAvailable(), 'others wait while the probe runs');
    }

    public function testSuccessfulProbeClosesCircuit(): void
    {
        $this->openCircuit();
        $this->now += 31.0;
        $probe = $this->breaker();

        self::assertTrue($probe->isAvailable());
        $probe->recordSuccess();

        self::assertSame(CircuitBreaker::STATE_CLOSED, $this->breaker()->state());
        self::assertTrue($this->breaker()->isAvailable());
    }

    public function testFailedProbeReopensCircuitForAnotherCooldown(): void
    {
        $this->openCircuit();
        $this->now += 31.0;
        $probe = $this->breaker();

        self::assertTrue($probe->isAvailable());
        $probe->recordFailure();

        self::assertSame(CircuitBreaker::STATE_OPEN, $this->breaker()->state());
        $this->now += 29.0;
        self::assertFalse($this->breaker()->isAvailable());
    }

    public function testLostProbeIsReplacedAfterProbeTimeout(): void
    {
        $this->openCircuit();
        $this->now += 31.0;
        self::assertTrue($this->breaker()->isAvailable()); // probe never reports back

        $this->now += 11.0;
        self::assertTrue($this->breaker()->isAvailable(), 'a new probe is allowed');
    }

    public function testCallUsesFallbackWhenOpenWithoutRunningOperation(): void
    {
        $this->openCircuit();
        $ran = false;

        $result = $this->breaker()->call(
            function () use (&$ran): string {
                $ran = true;

                return 'live';
            },
            static fn (\Throwable $e): string => $e instanceof CircuitOpenException ? 'fallback' : 'other',
        );

        self::assertSame('fallback', $result);
        self::assertFalse($ran);
    }

    public function testCallThrowsCircuitOpenExceptionWithoutFallback(): void
    {
        $this->openCircuit();

        $this->expectException(CircuitOpenException::class);
        $this->breaker()->call(static fn (): string => 'live');
    }

    public function testCallRecordsFailureAndRethrows(): void
    {
        $breaker = $this->breaker();

        for ($i = 0; $i < 3; $i++) {
            try {
                $breaker->call(static function (): string {
                    throw new RuntimeException('down');
                });
                self::fail('Expected RuntimeException');
            } catch (CircuitOpenException) {
                self::fail('Circuit must not be open before the threshold');
            } catch (RuntimeException) {
                // expected
            }
        }

        self::assertSame(CircuitBreaker::STATE_OPEN, $breaker->state());
    }

    public function testUnusableStorageFailsSafeAsClosed(): void
    {
        // A path below a regular file can never be created as a directory.
        $file = $this->dir . '.blocker';
        file_put_contents($file, '');
        try {
            $breaker = $this->breaker($file . '/state');
            for ($i = 0; $i < 5; $i++) {
                $breaker->recordFailure();
            }

            self::assertTrue($breaker->isAvailable());
            self::assertSame(CircuitBreaker::STATE_CLOSED, $breaker->state());
        } finally {
            unlink($file);
        }
    }

    public function testCorruptStateFileIsTreatedAsClosed(): void
    {
        mkdir($this->dir, 0700, true);
        file_put_contents($this->dir . '/test-dep.json', '{not json');

        self::assertTrue($this->breaker()->isAvailable());
    }

    public function testRejectsUnsafeNames(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new CircuitBreaker('../etc/passwd', $this->dir);
    }

    private function openCircuit(): void
    {
        $breaker = $this->breaker();
        for ($i = 0; $i < 3; $i++) {
            $breaker->recordFailure();
        }
        self::assertSame(CircuitBreaker::STATE_OPEN, $breaker->state());
    }
}
