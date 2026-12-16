<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Idempotency;

use InventoryApp\Infrastructure\Canonical\InvalidIdempotencyKeyException;
use InventoryApp\Infrastructure\Http\Controllers\BarcodeController;
use InventoryApp\Infrastructure\Idempotency\IdempotencyConflictException;
use InventoryApp\Infrastructure\Idempotency\LegacyStockMutationGuard;
use PDO;
use PHPUnit\Framework\TestCase;

class LegacyStockMutationGuardTest extends TestCase
{
    private PDO $pdo;
    private LegacyStockMutationGuard $guard;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        // Same shape as docker/postgres/init/23_stock_mutation_keys.sql.
        $this->pdo->exec("CREATE TABLE stock_mutation_keys (
            tenant_id VARCHAR(100) NOT NULL, mutation_id VARCHAR(100) NOT NULL, fingerprint CHAR(64) NOT NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'PENDING', response_status INT, response_body TEXT,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, completed_at TIMESTAMP,
            PRIMARY KEY (tenant_id, mutation_id))");
        $this->guard = new LegacyStockMutationGuard($this->pdo);
    }

    private function rows(): array
    {
        return $this->pdo->query('SELECT * FROM stock_mutation_keys')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function testRunsOnceAndReplaysTheStoredResponse(): void
    {
        $calls = 0;
        $mutate = function () use (&$calls): array {
            $calls++;
            return ['status' => 200, 'content' => '{"quantity":7}'];
        };

        $first = $this->guard->run('t1', 'k1', 'fp', $mutate);
        $second = $this->guard->run('t1', 'k1', 'fp', $mutate);

        $this->assertSame(['status' => 200, 'content' => '{"quantity":7}', 'replayed' => false], $first);
        $this->assertSame(['status' => 200, 'content' => '{"quantity":7}', 'replayed' => true], $second);
        $this->assertSame(1, $calls);
        $this->assertSame('COMPLETED', $this->rows()[0]['status']);
    }

    public function testReuseWithADifferentRequestIs422(): void
    {
        $this->guard->run('t1', 'k1', 'fp-a', fn () => ['status' => 200, 'content' => '{}']);
        try {
            $this->guard->run('t1', 'k1', 'fp-b', fn () => ['status' => 200, 'content' => '{}']);
            $this->fail('expected a conflict');
        } catch (IdempotencyConflictException $e) {
            $this->assertSame(422, $e->status);
        }
    }

    public function testAPendingKeyIs409AndTheMutationIsNotRunAgain(): void
    {
        $this->pdo->exec("INSERT INTO stock_mutation_keys (tenant_id, mutation_id, fingerprint) VALUES ('t1', 'k1', 'fp')");
        $ran = false;
        try {
            $this->guard->run('t1', 'k1', 'fp', function () use (&$ran): array {
                $ran = true;
                return ['status' => 200, 'content' => '{}'];
            });
            $this->fail('expected a conflict');
        } catch (IdempotencyConflictException $e) {
            $this->assertSame(409, $e->status);
        }
        $this->assertFalse($ran);
    }

    /** A guard on a fixed clock, and a PENDING row left by a holder that crashed at $crashedAt. */
    private function crashedClaim(string $crashedAt, string $fingerprint = 'fp'): void
    {
        $this->pdo->prepare("INSERT INTO stock_mutation_keys (tenant_id, mutation_id, fingerprint, status, created_at) VALUES ('t1', 'k1', ?, 'PENDING', ?)")
            ->execute([$fingerprint, (new \DateTimeImmutable($crashedAt))->format('Y-m-d H:i:s.uP')]);
    }

    private function guardAt(string $now, int $lease = 60): LegacyStockMutationGuard
    {
        return new LegacyStockMutationGuard($this->pdo, $lease, static fn () => new \DateTimeImmutable($now));
    }

    public function testAStalePendingKeyStays409WhileTheLeaseIsLive(): void
    {
        $this->crashedClaim('2026-12-15T12:00:00+00:00');
        try {
            $this->guardAt('2026-12-15T12:00:59+00:00')->run('t1', 'k1', 'fp', fn () => $this->fail('must not run'));
            $this->fail('expected a conflict');
        } catch (IdempotencyConflictException $e) {
            $this->assertSame(409, $e->status);
        }
    }

    public function testARetryTakesOverAnExpiredPendingKeyThenReplays(): void
    {
        $this->crashedClaim('2026-12-15T12:00:00+00:00');
        $guard = $this->guardAt('2026-12-15T12:01:01+00:00');
        $calls = 0;
        $mutate = function () use (&$calls): array {
            $calls++;
            return ['status' => 201, 'content' => '{"quantity":3}'];
        };

        $log = ini_set('error_log', '/dev/null');
        try {
            $first = $guard->run('t1', 'k1', 'fp', $mutate);
            $second = $guard->run('t1', 'k1', 'fp', $mutate);
        } finally {
            ini_set('error_log', (string)$log);
        }

        $this->assertSame(['status' => 201, 'content' => '{"quantity":3}', 'replayed' => false], $first);
        $this->assertTrue($second['replayed']);
        $this->assertSame(1, $calls);
        $this->assertSame('COMPLETED', $this->rows()[0]['status']);
    }

    public function testAnExpiredKeyStill422sForADifferentRequest(): void
    {
        $this->crashedClaim('2026-12-15T12:00:00+00:00', 'fp-a');
        try {
            $this->guardAt('2026-12-15T13:00:00+00:00')->run('t1', 'k1', 'fp-b', fn () => $this->fail('must not run'));
            $this->fail('expected a conflict');
        } catch (IdempotencyConflictException $e) {
            $this->assertSame(422, $e->status);
        }
    }

    public function testOnlyOneRetryWinsTheTakeover(): void
    {
        $this->crashedClaim('2026-12-15T12:00:00+00:00');
        $guard = $this->guardAt('2026-12-15T12:01:01+00:00');
        $log = ini_set('error_log', '/dev/null');
        try {
            // The second retry arrives while the first (which took over) is still running.
            $result = $guard->run('t1', 'k1', 'fp', function () use ($guard): array {
                try {
                    $guard->run('t1', 'k1', 'fp', fn () => $this->fail('must not run twice'));
                    $this->fail('expected a conflict');
                } catch (IdempotencyConflictException $e) {
                    $this->assertSame(409, $e->status);
                }
                return ['status' => 200, 'content' => '{}'];
            });
        } finally {
            ini_set('error_log', (string)$log);
        }
        $this->assertFalse($result['replayed']);
    }

    public function testFailuresReleaseTheKey(): void
    {
        $result = $this->guard->run('t1', 'k1', 'fp', fn () => ['status' => 400, 'content' => '{"error":"short"}']);
        $this->assertSame(['status' => 400, 'content' => '{"error":"short"}', 'replayed' => false], $result);
        $this->assertSame([], $this->rows());

        try {
            $this->guard->run('t1', 'k1', 'fp', function (): array {
                throw new \RuntimeException('db down');
            });
            $this->fail('expected the error');
        } catch (\RuntimeException $e) {
            $this->assertSame('db down', $e->getMessage());
        }
        $this->assertSame([], $this->rows());

        $this->assertFalse($this->guard->run('t1', 'k1', 'fp', fn () => ['status' => 200, 'content' => 'ok'])['replayed']);
    }

    public function testKeysArePerTenant(): void
    {
        $calls = 0;
        $mutate = function () use (&$calls): array {
            $calls++;
            return ['status' => 200, 'content' => '{}'];
        };
        $this->guard->run('t1', 'k1', 'fp', $mutate);
        $this->guard->run('t2', 'k1', 'other', $mutate);
        $this->assertSame(2, $calls);
    }

    public function testKeyFrom(): void
    {
        $this->assertSame('k1', LegacyStockMutationGuard::keyFrom(' k1 ', []));
        $this->assertSame('k2', LegacyStockMutationGuard::keyFrom(null, ['mutationId' => 'k2']));
        $this->assertSame('k3', LegacyStockMutationGuard::keyFrom('k3', ['mutationId' => 'k3']));
        $this->assertNull(LegacyStockMutationGuard::keyFrom(null, []));
        foreach ([['a', ['mutationId' => 'b']], ['  ', []], [null, ['mutationId' => str_repeat('x', 101)]]] as [$h, $b]) {
            try {
                LegacyStockMutationGuard::keyFrom($h, $b);
                $this->fail('expected an invalid key');
            } catch (InvalidIdempotencyKeyException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testFingerprintIgnoresFieldOrder(): void
    {
        $this->assertSame(
            LegacyStockMutationGuard::fingerprint(['a' => 1, 'b' => 'x']),
            LegacyStockMutationGuard::fingerprint(['b' => 'x', 'a' => 1])
        );
        $this->assertNotSame(
            LegacyStockMutationGuard::fingerprint(['a' => 1]),
            LegacyStockMutationGuard::fingerprint(['a' => 2])
        );
    }

    public function testScanBodyAcceptsTheClientShapeAndTheOldShape(): void
    {
        $this->assertSame(
            ['rawScan' => 'B1', 'context' => 'receiving', 'payload' => ['amount' => 5, 'location_id' => 'dock']],
            BarcodeController::normalizeScanBody(['barcodeValue' => 'B1', 'context' => 'RECEIVING', 'scannedAmount' => 5, 'locationId' => 'dock'])
        );
        $this->assertSame(
            ['rawScan' => 'R1', 'context' => 'pos', 'payload' => ['amount' => 2, 'locationId' => 'L', 'location_id' => 'L']],
            BarcodeController::normalizeScanBody(['rawScan' => 'R1', 'context' => 'pos', 'payload' => ['amount' => 2, 'locationId' => 'L']])
        );
        $this->assertSame(
            ['rawScan' => null, 'context' => null, 'payload' => []],
            BarcodeController::normalizeScanBody([])
        );
    }
}
