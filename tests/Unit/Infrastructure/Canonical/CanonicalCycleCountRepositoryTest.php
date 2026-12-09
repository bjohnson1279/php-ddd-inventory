<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Canonical;

use InventoryApp\Infrastructure\Canonical\CanonicalCycleCountRepository;
use InventoryApp\Infrastructure\Canonical\CycleCountNotFoundException;
use InventoryApp\Infrastructure\Canonical\CycleCountStateException;
use InvalidArgumentException;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

/**
 * SQL-shape checks only. Real isolation under forced RLS and a NOBYPASSRLS role is proven by
 * the parent repository's tests/harness/test_canonical_cycle_counts.py against PostgreSQL 16.
 */
class CanonicalCycleCountRepositoryTest extends TestCase
{
    /** @return array{0: PDO, 1: \ArrayObject, 2: \ArrayObject, 3: \ArrayObject} */
    private function pdo(array $fetchQueue): array
    {
        $sql = new \ArrayObject();
        $params = new \ArrayObject();
        $tx = new \ArrayObject();
        $inTx = false;
        $queue = $fetchQueue;
        $pdo = $this->createMock(PDO::class);
        $pdo->method('beginTransaction')->willReturnCallback(function () use (&$inTx, $tx) { $inTx = true; $tx->append('begin'); return true; });
        $pdo->method('commit')->willReturnCallback(function () use (&$inTx, $tx) { $inTx = false; $tx->append('commit'); return true; });
        $pdo->method('rollBack')->willReturnCallback(function () use (&$inTx, $tx) { $inTx = false; $tx->append('rollback'); return true; });
        $pdo->method('inTransaction')->willReturnCallback(function () use (&$inTx) { return $inTx; });
        $pdo->method('prepare')->willReturnCallback(function (string $q) use ($sql, $params, &$queue) {
            $sql->append($q);
            $stmt = $this->createMock(PDOStatement::class);
            $stmt->method('execute')->willReturnCallback(function ($p = null) use ($params) { $params->append($p); return true; });
            $stmt->method('bindValue')->willReturn(true);
            $stmt->method('fetch')->willReturnCallback(function () use (&$queue) { return $queue ? array_shift($queue) : false; });
            $stmt->method('fetchColumn')->willReturnCallback(function () use (&$queue) { return $queue ? array_shift($queue) : false; });
            $stmt->method('fetchAll')->willReturn([]);
            return $stmt;
        });
        return [$pdo, $sql, $params, $tx];
    }

    private function row(string $status = 'PENDING'): array
    {
        return [
            'tenant_id' => 't1', 'id' => 'cc-1', 'name' => 'Count', 'status' => $status, 'abc_class' => 'A',
            'zone' => null, 'location_id' => null, 'is_blind' => 'f', 'created_by' => null,
            'created_at' => '2026-12-09 00:00:00+00', 'completed_at' => null, 'version' => 0,
        ];
    }

    public function testRejectsReservedSchemaAndEmptyTenant(): void
    {
        [$pdo] = $this->pdo([]);
        $this->expectException(InvalidArgumentException::class);
        new CanonicalCycleCountRepository($pdo, 'public');
    }

    public function testEveryCallSetsTenantContextFirst(): void
    {
        [$pdo, $sql, $params] = $this->pdo([$this->row()]);
        (new CanonicalCycleCountRepository($pdo))->start('t1', 'cc-1', 'Count');
        $this->assertStringContainsString("set_config('inventory.tenant_id'", $sql[0]);
        $this->assertSame([':tenant_id' => 't1'], $params[0]);
        $this->assertStringContainsString('INSERT INTO "inventory"."cycle_counts"', $sql[1]);
    }

    public function testEmptyTenantIsRefusedBeforeAnyQuery(): void
    {
        [$pdo, $sql] = $this->pdo([]);
        try {
            (new CanonicalCycleCountRepository($pdo))->list('  ');
            $this->fail('expected exception');
        } catch (InvalidArgumentException) {
        }
        $this->assertCount(0, $sql);
    }

    public function testSubmitMissingCountRollsBack(): void
    {
        [$pdo, , , $tx] = $this->pdo([]);
        try {
            (new CanonicalCycleCountRepository($pdo))->submit('t1', 'cc-404', [['sku' => 'S', 'countedQuantity' => 1]]);
            $this->fail('expected exception');
        } catch (CycleCountNotFoundException) {
        }
        $this->assertSame(['begin', 'rollback'], $tx->getArrayCopy());
    }

    public function testSubmitCompletedCountIsRefused(): void
    {
        [$pdo] = $this->pdo([$this->row('COMPLETED')]);
        $this->expectException(CycleCountStateException::class);
        (new CanonicalCycleCountRepository($pdo))->submit('t1', 'cc-1', []);
    }

    public function testSubmitValidatesLinesBeforeOpeningTransaction(): void
    {
        [$pdo, $sql] = $this->pdo([]);
        foreach ([[['sku' => '', 'countedQuantity' => 1]], [['sku' => 'S', 'countedQuantity' => -1]], [['sku' => 'S']]] as $lines) {
            try {
                (new CanonicalCycleCountRepository($pdo))->submit('t1', 'cc-1', $lines);
                $this->fail('expected exception');
            } catch (InvalidArgumentException) {
            }
        }
        $this->assertCount(0, $sql);
    }

    public function testSubmitReconcilesStockAndRecordsMovementInOneTransaction(): void
    {
        $completed = $this->row('COMPLETED');
        $completed['completed_at'] = '2026-12-09 00:01:00+00';
        [$pdo, $sql, , $tx] = $this->pdo([
            $this->row(),                                              // locked header
            'var-1',                                                   // variant by sku
            ['quantity' => '10.000000', 'allocated' => '0.000000', 'version' => 3], // locked stock
            $completed,                                                // final header
        ]);
        $result = (new CanonicalCycleCountRepository($pdo))->submit('t1', 'cc-1', [['sku' => 'SKU-1', 'countedQuantity' => 8]]);

        $this->assertSame(['begin', 'commit'], $tx->getArrayCopy());
        $this->assertSame('COMPLETED', $result['count']['status']);
        $this->assertSame('10.000000', $result['lines'][0]['previousQuantity']);
        $this->assertNotNull($result['lines'][0]['stockMovementId']);
        $all = implode("\n", $sql->getArrayCopy());
        $this->assertStringContainsString('FOR UPDATE', $all);
        $this->assertStringContainsString('UPDATE "inventory"."stock"', $all);
        $this->assertStringContainsString('INSERT INTO "inventory"."stock_movements"', $all);
        $this->assertStringContainsString('INSERT INTO "inventory"."cycle_count_lines"', $all);
    }

    public function testUnchangedCountWritesNoMovement(): void
    {
        [$pdo, $sql] = $this->pdo([
            $this->row(), 'var-1', ['quantity' => '8.000000', 'allocated' => '0', 'version' => 1], $this->row('COMPLETED'),
        ]);
        $result = (new CanonicalCycleCountRepository($pdo))->submit('t1', 'cc-1', [['sku' => 'SKU-1', 'countedQuantity' => '8']]);
        $this->assertNull($result['lines'][0]['stockMovementId']);
        $this->assertStringNotContainsString('stock_movements', implode("\n", $sql->getArrayCopy()));
    }

    public function testCountBelowAllocationIsRefused(): void
    {
        [$pdo] = $this->pdo([$this->row(), 'var-1', ['quantity' => '10', 'allocated' => '4', 'version' => 1]]);
        $this->expectException(CycleCountStateException::class);
        (new CanonicalCycleCountRepository($pdo))->submit('t1', 'cc-1', [['sku' => 'SKU-1', 'countedQuantity' => 3]]);
    }
}
