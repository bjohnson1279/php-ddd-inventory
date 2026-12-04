<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Canonical;

use InvalidArgumentException;
use InventoryApp\Infrastructure\Canonical\CanonicalExtendedFeaturesRepository;
use InventoryApp\Infrastructure\Canonical\InsufficientCostLayersException;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

class CanonicalExtendedFeaturesRepositoryTest extends TestCase
{
    public function testRejectsInvalidSchema(): void
    {
        $pdo = $this->createMock(PDO::class);
        foreach (['public', 'pg_catalog', '1bad'] as $bad) {
            try {
                new CanonicalExtendedFeaturesRepository($pdo, $bad);
                $this->fail("Expected InvalidArgumentException for {$bad}");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('Invalid canonical schema name', $e->getMessage());
            }
        }
        $this->assertSame('inventory', (new CanonicalExtendedFeaturesRepository($pdo, 'inventory'))->getSchema());
    }

    public function testConsumeCostLayersFifoAndInsufficient(): void
    {
        $rls = $this->createMock(PDOStatement::class);
        $rls->method('execute')->willReturn(true);

        $sel = $this->createMock(PDOStatement::class);
        $sel->method('execute')->willReturn(true);
        $sel->method('fetchAll')->willReturn([
            ['id' => 'l-1', 'remaining_quantity' => '4', 'unit_cost_cents' => 100],
            ['id' => 'l-2', 'remaining_quantity' => '5', 'unit_cost_cents' => 200],
        ]);

        $upd1 = $this->createMock(PDOStatement::class);
        $upd1->method('execute')->willReturn(true);
        $upd2 = $this->createMock(PDOStatement::class);
        $upd2->method('execute')->willReturn(true);

        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->once())->method('beginTransaction')->willReturn(true);
        $pdo->expects($this->once())->method('commit')->willReturn(true);
        $pdo->method('prepare')->willReturnOnConsecutiveCalls($rls, $sel, $upd1, $upd2);

        $repo = new CanonicalExtendedFeaturesRepository($pdo, 'inventory');
        $res = $repo->consumeCostLayers('t-1', 'v-1', 'loc-1', 6, 'FIFO');
        $this->assertSame(800, $res['totalCostCents']);
        $this->assertCount(2, $res['allocations']);

        $emptySel = $this->createMock(PDOStatement::class);
        $emptySel->method('execute')->willReturn(true);
        $emptySel->method('fetchAll')->willReturn([]);
        $pdo2 = $this->createMock(PDO::class);
        $pdo2->method('beginTransaction')->willReturn(true);
        $pdo2->method('inTransaction')->willReturn(true);
        $pdo2->expects($this->once())->method('rollBack')->willReturn(true);
        $pdo2->method('prepare')->willReturnOnConsecutiveCalls($rls, $emptySel);

        $this->expectException(InsufficientCostLayersException::class);
        (new CanonicalExtendedFeaturesRepository($pdo2, 'inventory'))->consumeCostLayers('t-1', 'v-1', 'loc-1', 3);
    }

    public function testReceivePurchaseOrderLineTransitionsToReceived(): void
    {
        $rls = $this->createMock(PDOStatement::class);
        $rls->method('execute')->willReturn(true);

        $upd = $this->createMock(PDOStatement::class);
        $upd->method('execute')->willReturn(true);
        $upd->method('rowCount')->willReturn(1);

        $lines = $this->createMock(PDOStatement::class);
        $lines->method('execute')->willReturn(true);
        $lines->method('fetchAll')->willReturn([
            ['id' => 'pol-1', 'variant_id' => 'v-1', 'ordered_quantity' => '10', 'received_quantity' => '10', 'unit_cost_cents' => 500],
        ]);

        $po = $this->createMock(PDOStatement::class);
        $po->method('execute')->willReturn(true);
        $po->method('fetch')->willReturn([
            'tenant_id' => 't-1',
            'id' => 'po-1',
            'supplier_id' => 'sup-1',
            'location_id' => 'loc-1',
            'po_number' => 'PO-1',
            'status' => 'RECEIVED',
            'currency' => 'USD',
        ]);

        $pdo = $this->createMock(PDO::class);
        $pdo->expects($this->once())->method('beginTransaction')->willReturn(true);
        $pdo->expects($this->once())->method('commit')->willReturn(true);
        $pdo->method('prepare')->willReturnOnConsecutiveCalls($rls, $upd, $lines, $po);

        $repo = new CanonicalExtendedFeaturesRepository($pdo, 'inventory');
        $out = $repo->receivePurchaseOrderLine('t-1', 'po-1', 'v-1', 10);
        $this->assertSame('RECEIVED', $out['status']);
    }
}
