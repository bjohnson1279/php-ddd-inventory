<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Inventory\Services;

use Exception;
use InventoryApp\Domain\Inventory\Entities\WarehouseLocation;
use InventoryApp\Domain\Inventory\Repositories\WarehouseLocationRepositoryInterface;
use InventoryApp\Domain\Inventory\Services\PickingRouteOptimizer;
use InventoryApp\Domain\Inventory\ValueObjects\LocationId;
use PHPUnit\Framework\TestCase;

class PickingRouteOptimizerTest extends TestCase
{
    public function testOptimizeRouteReturnsEmptyArrayWhenNoItemsProvided(): void
    {
        $repo = $this->createMock(WarehouseLocationRepositoryInterface::class);
        $repo->expects($this->never())->method('findByIds');

        $optimizer = new PickingRouteOptimizer($repo);
        $this->assertSame([], $optimizer->optimizeRoute([]));
    }

    public function testOptimizeRouteThrowsWhenLocationNotFound(): void
    {
        $repo = $this->createMock(WarehouseLocationRepositoryInterface::class);
        $repo->method('findByIds')->willReturn([]);

        $optimizer = new PickingRouteOptimizer($repo);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Warehouse location with ID LOC-MISSING not found.');
        $optimizer->optimizeRoute([
            ['sku' => 'SKU-1', 'locationId' => 'LOC-MISSING', 'quantity' => 2],
        ]);
    }

    public function testOptimizeRouteGroupsByWarehouseAndAppliesSerpentineOrdering(): void
    {
        $loc1 = new WarehouseLocation(new LocationId('LOC-1'), 'WH-1', 'Z1', 'Aisle 1', 'R2', 'S1', 'B1', 1000, 1.0);
        $loc2 = new WarehouseLocation(new LocationId('LOC-2'), 'WH-1', 'Z1', 'Aisle 1', 'R1', 'S2', 'B1', 1000, 1.0);
        $loc3 = new WarehouseLocation(new LocationId('LOC-3'), 'WH-1', 'Z1', 'Aisle 1', 'R1', 'S1', 'B2', 1000, 1.0);
        $loc4 = new WarehouseLocation(new LocationId('LOC-4'), 'WH-1', 'Z1', 'Aisle 1', 'R1', 'S1', 'B1', 1000, 1.0);
        // Even aisle (aisle 2): serpentine reverses rack/shelf/bin order
        $loc5 = new WarehouseLocation(new LocationId('LOC-5'), 'WH-1', 'Z1', 'Aisle 2', 'R1', 'S1', 'B1', 1000, 1.0);
        $loc6 = new WarehouseLocation(new LocationId('LOC-6'), 'WH-1', 'Z1', 'Aisle 2', 'R2', 'S1', 'B1', 1000, 1.0);
        // Alphabetic aisle in WH-2 (A=1 odd, B=2 even)
        $loc7 = new WarehouseLocation(new LocationId('LOC-7'), 'WH-2', 'Z2', 'B', 'R1', 'S1', 'B1', 1000, 1.0);
        $loc8 = new WarehouseLocation(new LocationId('LOC-8'), 'WH-2', 'Z2', 'B', 'R1', 'S2', 'B1', 1000, 1.0);
        $loc9 = new WarehouseLocation(new LocationId('LOC-9'), 'WH-2', 'Z2', 'A', 'R1', 'S1', 'B1', 1000, 1.0);

        $repo = $this->createMock(WarehouseLocationRepositoryInterface::class);
        $repo->method('findByIds')->willReturn([
            'LOC-1' => $loc1,
            'LOC-2' => $loc2,
            'LOC-3' => $loc3,
            'LOC-4' => $loc4,
            'LOC-5' => $loc5,
            'LOC-6' => $loc6,
            'LOC-7' => $loc7,
            'LOC-8' => $loc8,
            'LOC-9' => $loc9,
        ]);

        $optimizer = new PickingRouteOptimizer($repo);
        $result = $optimizer->optimizeRoute([
            ['sku' => 'S5', 'locationId' => 'LOC-5', 'quantity' => 1],
            ['sku' => 'S1', 'locationId' => 'LOC-1', 'quantity' => 1],
            ['sku' => 'S2', 'locationId' => 'LOC-2', 'quantity' => 1],
            ['sku' => 'S3', 'locationId' => 'LOC-3', 'quantity' => 1],
            ['sku' => 'S4', 'locationId' => 'LOC-4', 'quantity' => 1],
            ['sku' => 'S6', 'locationId' => 'LOC-6', 'quantity' => 1],
            ['sku' => 'S7', 'locationId' => 'LOC-7', 'quantity' => 1],
            ['sku' => 'S8', 'locationId' => 'LOC-8', 'quantity' => 1],
            ['sku' => 'S9', 'locationId' => 'LOC-9', 'quantity' => 1],
        ]);

        $this->assertCount(2, $result);
        $byWh = [];
        foreach ($result as $group) {
            $byWh[$group['warehouseId']] = array_column($group['items'], 'sku');
        }

        // WH-1: Aisle 1 ascending (S4, S3, S2, S1), then Aisle 2 descending (S6, S5)
        $this->assertSame(['S4', 'S3', 'S2', 'S1', 'S6', 'S5'], $byWh['WH-1']);
        // WH-2: Aisle A (index 1), then Aisle B (index 2, descending shelf: S8 then S7)
        $this->assertSame(['S9', 'S8', 'S7'], $byWh['WH-2']);
    }
}
