<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Inventory\Services;

use Illuminate\Database\Capsule\Manager as Capsule;
use InventoryApp\Domain\Inventory\Entities\Product;
use InventoryApp\Domain\Inventory\Entities\WarehouseLocation;
use InventoryApp\Domain\Inventory\Exceptions\CapacityExceededException;
use InventoryApp\Domain\Inventory\Repositories\ProductRepositoryInterface;
use InventoryApp\Domain\Inventory\Repositories\WarehouseLocationRepositoryInterface;
use InventoryApp\Domain\Inventory\Services\WMSCapacityService;
use InventoryApp\Domain\Inventory\ValueObjects\Department;
use InventoryApp\Domain\Inventory\ValueObjects\LocationId;
use InventoryApp\Domain\Inventory\ValueObjects\Quantity;
use InventoryApp\Domain\Inventory\ValueObjects\SKU;
use InventoryApp\Infrastructure\Persistence\SqliteSetup;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Support\UsesInMemorySqlite;

class WMSCapacityServiceTest extends TestCase
{
    use UsesInMemorySqlite;

    protected function setUp(): void
    {
        $capsule = $this->bootInMemorySqlite();
        require_once __DIR__ . '/../../../../../src/Infrastructure/Persistence/sqlite_setup.php';
        SqliteSetup::createSchema($capsule->getConnection());
    }

    protected function tearDown(): void
    {
        $this->restoreCapsuleState();
    }

    public function testUnconstrainedLocationPassesWithoutChecks(): void
    {
        $locRepo = $this->createMock(WarehouseLocationRepositoryInterface::class);
        $locRepo->method('findById')->willReturn(null);

        $service = new WMSCapacityService($this->createMock(ProductRepositoryInterface::class), $locRepo);
        $service->validateCapacity('LOC-UNCONSTRAINED', [['sku' => 'SKU-1', 'mode' => 'delta', 'quantity' => 9999]]);
        $this->assertTrue(true);
    }

    public function testValidatesWithinLimitsAndThrowsOnWeightOrVolumeExceeded(): void
    {
        Capsule::table('products')->insert([
            'id' => 'p-1',
            'tenant_id' => 't1',
            'sku' => 'SKU-1',
            'name' => 'Heavy Box',
            'department' => 'General',
            'reorder_threshold' => 5,
            'version_id' => 1,
            'weight_grams' => 1000,
            'volume_cubic_meters' => 1.5,
        ]);
        Capsule::table('product_locations')->insert([
            'product_id' => 'p-1',
            'location_id' => 'WH1-Z1-A1-R1-S1-B1',
            'stock_quantity' => 2,
        ]);

        $loc = new WarehouseLocation(new LocationId('WH1-Z1-A1-R1-S1-B1'), 'WH1', 'Z1', 'A1', 'R1', 'S1', 'B1', 5000, 6.0);
        $product = new Product('p-1', new SKU('SKU-1'), 'Heavy Box', new Department('General'), new Quantity(5), 1, 1000, 1.5);

        $locRepo = $this->createMock(WarehouseLocationRepositoryInterface::class);
        $locRepo->method('findById')->willReturn($loc);

        $prodRepo = $this->createMock(ProductRepositoryInterface::class);
        $prodRepo->method('findBySkus')->willReturn(['SKU-1' => $product]);

        $service = new WMSCapacityService($prodRepo, $locRepo);

        // Within limits: 2 + 1 = 3 units => 3000g <= 5000g, 4.5m3 <= 6.0m3
        $service->validateCapacity('WH1-Z1-A1-R1-S1-B1', [
            ['sku' => 'SKU-1', 'mode' => 'delta', 'quantity' => 1],
        ]);
        $this->assertTrue(true);

        // Exceeds weight: absolute 6 units => 6000g > 5000g
        try {
            $service->validateCapacity('WH1-Z1-A1-R1-S1-B1', [
                ['sku' => 'SKU-1', 'mode' => 'absolute', 'quantity' => 6],
            ]);
            $this->fail('Expected weight CapacityExceededException');
        } catch (CapacityExceededException $e) {
            $this->assertStringContainsString('weight', strtolower($e->getMessage()));
        }

        // Exceeds volume only: absolute 5 units => 5000g <= 5000g, 7.5m3 > 6.0m3
        $this->expectException(CapacityExceededException::class);
        $service->validateCapacity('WH1-Z1-A1-R1-S1-B1', [
            ['sku' => 'SKU-1', 'mode' => 'absolute', 'quantity' => 5],
        ]);
    }
}
