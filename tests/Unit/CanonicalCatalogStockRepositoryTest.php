<?php

declare(strict_types=1);

namespace Tests\Unit;

use InventoryApp\Infrastructure\Canonical\CanonicalCatalogStockRepository;
use InventoryApp\Infrastructure\Canonical\IdempotencyKeyReuseException;
use InventoryApp\Infrastructure\Canonical\InsufficientStockException;
use InventoryApp\Infrastructure\Canonical\InvalidIdempotencyKeyException;
use InventoryApp\Infrastructure\Canonical\OptimisticConcurrencyException;
use InvalidArgumentException;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

class CanonicalCatalogStockRepositoryTest extends TestCase
{
    private function makePdoMock(array $fetchQueue, array $fetchAllResult = []): array
    {
        $executedSql = new \ArrayObject();
        $inTx = false;
        $queue = $fetchQueue;

        $pdo = $this->createMock(PDO::class);
        $pdo->method('beginTransaction')->willReturnCallback(function () use (&$inTx) {
            $inTx = true;
            return true;
        });
        $pdo->method('commit')->willReturnCallback(function () use (&$inTx) {
            $inTx = false;
            return true;
        });
        $pdo->method('rollBack')->willReturnCallback(function () use (&$inTx) {
            $inTx = false;
            return true;
        });
        $pdo->method('inTransaction')->willReturnCallback(function () use (&$inTx) {
            return $inTx;
        });
        $pdo->method('prepare')->willReturnCallback(function (string $sql) use ($executedSql, &$queue, $fetchAllResult) {
            $executedSql->append($sql);
            $stmt = $this->createMock(PDOStatement::class);
            $stmt->method('execute')->willReturn(true);
            $stmt->method('fetch')->willReturnCallback(function () use (&$queue) {
                return count($queue) > 0 ? array_shift($queue) : false;
            });
            $stmt->method('fetchAll')->willReturn($fetchAllResult);
            return $stmt;
        });

        return [$pdo, $executedSql];
    }

    public function testSchemaAndTenantValidation(): void
    {
        [$pdo] = $this->makePdoMock([]);
        $repo = new CanonicalCatalogStockRepository($pdo, 'inventory');
        $this->assertSame('inventory', $repo->getSchema());

        foreach (['public', 'pg_catalog', 'information_schema', 'bad-name', '1abc'] as $bad) {
            try {
                new CanonicalCatalogStockRepository($pdo, $bad);
                $this->fail("Expected InvalidArgumentException for {$bad}");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('Invalid canonical schema name', $e->getMessage());
            }
        }

        $this->expectException(InvalidArgumentException::class);
        $repo->ensureTenantAndLocation('  ', 'T', 'l1', 'L');
    }

    public function testEnsureTenantCatalogBarcodeAndGetStock(): void
    {
        $baseRow = [
            'tenant_id' => 't1',
            'variant_id' => 'v1',
            'sku' => 'SKU-1',
            'location_id' => 'loc-1',
            'quantity' => '10.000000',
            'allocated' => '2.000000',
            'in_transit' => '0.000000',
            'version' => 1,
        ];
        [$pdo, $sqlLog] = $this->makePdoMock([$baseRow, false]);
        $repo = new CanonicalCatalogStockRepository($pdo, 'inventory');

        $repo->ensureTenantAndLocation('t1', 'Tenant 1', 'loc-1', 'Main WH');
        $repo->upsertProductAndVariant('t1', 'p1', 'Widget', 'v1', 'SKU-1', 'Default', 1250);
        $repo->assignBarcode('t1', 'BC-1', 'v1', true);

        $found = $repo->getStockBySku('t1', 'SKU-1', 'loc-1');
        $this->assertNotNull($found);
        $this->assertSame('10.000000', $found['quantity']);
        $this->assertNull($repo->getStockBySku('t1', 'MISSING', 'loc-1'));

        $rlsCalls = array_filter($sqlLog->getArrayCopy(), fn (string $s) => str_contains($s, "set_config('inventory.tenant_id'"));
        $this->assertCount(5, $rlsCalls);
    }

    public function testReceiveDispatchIdempotencyConcurrencyAndMovements(): void
    {
        $baseRow = [
            'tenant_id' => 't1',
            'variant_id' => 'v1',
            'sku' => 'SKU-1',
            'location_id' => 'loc-1',
            'quantity' => '10.000000',
            'allocated' => '2.000000',
            'in_transit' => '0.000000',
            'version' => 1,
        ];
        $updatedRow = array_merge($baseRow, ['quantity' => '15.000000', 'version' => 2]);
        $dispatchedRow = array_merge($baseRow, ['quantity' => '7.000000', 'version' => 2]);

        [$pdo] = $this->makePdoMock([
            // receive insert
            false, false, $baseRow,
            // receive replay after later movements: the recorded outcome wins
            ['variant_id' => 'v1', 'location_id' => 'loc-1', 'quantity_after' => '10.000000', 'version_after' => 1, 'same_delta' => true],
            array_merge($baseRow, ['quantity' => '25.000000', 'version' => 3]),
            // receive version conflict missing
            false, false,
            // receive version conflict existing
            false, $baseRow,
            // receive update
            false, $baseRow, $updatedRow,
            // dispatch missing
            false, false,
            // dispatch version mismatch
            false, $baseRow,
            // dispatch insufficient
            false, $baseRow,
            // dispatch ok
            false, $baseRow, $dispatchedRow,
            // dispatch replay of a movement recorded before 0007
            ['variant_id' => 'v1', 'location_id' => 'loc-1', 'quantity_after' => null, 'version_after' => null, 'same_delta' => 't'],
            $dispatchedRow,
            // key reused for another quantity, then for another location
            ['variant_id' => 'v1', 'location_id' => 'loc-1', 'quantity_after' => '7.000000', 'version_after' => 2, 'same_delta' => false],
            ['variant_id' => 'v1', 'location_id' => 'loc-1', 'quantity_after' => '7.000000', 'version_after' => 2, 'same_delta' => true],
            // barcode lookup hit and miss
            ['variant_id' => 'v1', 'sku' => 'SKU-1'], false,
        ], [
            ['id' => 'mv-1', 'mutation_id' => 'm1', 'variant_id' => 'v1', 'location_id' => 'loc-1', 'quantity_delta' => '10.000000', 'reason' => 'receive', 'occurred_at' => '2026-12-03T00:00:00Z'],
        ]);

        $repo = new CanonicalCatalogStockRepository($pdo);

        $first = $repo->receiveStock('t1', 'v1', 'loc-1', 10, ' m1 ');
        $this->assertSame([1, 'm1', false], [$first['version'], $first['mutationId'], $first['replayed']]);
        $replay = $repo->receiveStock('t1', 'v1', 'loc-1', 10, 'm1');
        $this->assertSame(['10.000000', 1, true], [$replay['quantity'], $replay['version'], $replay['replayed']]);

        try {
            $repo->receiveStock('t1', 'v1', 'loc-1', 5, 'm2', 'receive', 2);
            $this->fail('Expected OptimisticConcurrencyException');
        } catch (OptimisticConcurrencyException $e) {
            $this->assertStringContainsString('Expected version 2', $e->getMessage());
        }

        try {
            $repo->receiveStock('t1', 'v1', 'loc-1', 5, 'm3', 'receive', 99);
            $this->fail('Expected OptimisticConcurrencyException');
        } catch (OptimisticConcurrencyException $e) {
            $this->assertStringContainsString('Version mismatch', $e->getMessage());
        }

        $this->assertSame(2, $repo->receiveStock('t1', 'v1', 'loc-1', 5, 'm4', 'receive', 1)['version']);

        try {
            $repo->dispatchStock('t1', 'v1', 'loc-1', 1, 'd1');
            $this->fail('Expected InsufficientStockException');
        } catch (InsufficientStockException $e) {
            $this->assertStringContainsString('No stock record', $e->getMessage());
        }

        try {
            $repo->dispatchStock('t1', 'v1', 'loc-1', 1, 'd2', 'dispatch', 9);
            $this->fail('Expected OptimisticConcurrencyException');
        } catch (OptimisticConcurrencyException $e) {
            $this->assertStringContainsString('Version mismatch', $e->getMessage());
        }

        try {
            $repo->dispatchStock('t1', 'v1', 'loc-1', 9, 'd3');
            $this->fail('Expected InsufficientStockException');
        } catch (InsufficientStockException $e) {
            $this->assertStringContainsString('Insufficient available stock', $e->getMessage());
        }

        $this->assertSame('7.000000', $repo->dispatchStock('t1', 'v1', 'loc-1', 3, 'd4', 'dispatch', 1)['quantity']);
        $legacy = $repo->dispatchStock('t1', 'v1', 'loc-1', 3, 'd4', 'dispatch', 1);
        $this->assertSame([2, true], [$legacy['version'], $legacy['replayed']]);
        foreach ([['loc-1', 4], ['loc-2', 3]] as [$loc, $qty]) {
            try {
                $repo->dispatchStock('t1', 'v1', $loc, $qty, 'd4');
                $this->fail('Expected IdempotencyKeyReuseException');
            } catch (IdempotencyKeyReuseException $e) {
                $this->assertStringContainsString('already used', $e->getMessage());
            }
        }
        $this->assertSame(['variantId' => 'v1', 'sku' => 'SKU-1'], $repo->findVariantByBarcode('t1', 'BC-1'));
        $this->assertNull($repo->findVariantByBarcode('t1', 'BC-404'));

        $mvs = $repo->listMovements('t1', 'v1', 'loc-1');
        $this->assertCount(1, $mvs);
        $this->assertSame('10.000000', $mvs[0]['quantity_delta']);
    }

    public function testIdempotencyKeyAndQuantityValidation(): void
    {
        [$pdo] = $this->makePdoMock([]);
        $repo = new CanonicalCatalogStockRepository($pdo);
        foreach (['', '   ', str_repeat('k', 101)] as $bad) {
            try {
                $repo->receiveStock('t1', 'v1', 'loc-1', 1, $bad);
                $this->fail('Expected InvalidIdempotencyKeyException');
            } catch (InvalidIdempotencyKeyException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->assertSame('k', CanonicalCatalogStockRepository::normalizeIdempotencyKey(' k '));
        foreach ([0, -1, 'abc', 'NaN'] as $bad) {
            try {
                $repo->dispatchStock('t1', 'v1', 'loc-1', $bad, 'k');
                $this->fail('Expected InvalidArgumentException');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('quantity must be positive', $e->getMessage());
            }
        }
    }
}
