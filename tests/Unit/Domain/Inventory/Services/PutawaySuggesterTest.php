<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Inventory\Services;

use Exception;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use InventoryApp\Domain\Inventory\Entities\Product;
use InventoryApp\Domain\Inventory\Entities\WarehouseLocation;
use InventoryApp\Domain\Inventory\Repositories\ProductRepositoryInterface;
use InventoryApp\Domain\Inventory\Repositories\WarehouseLocationRepositoryInterface;
use InventoryApp\Domain\Inventory\Services\PutawaySuggester;
use InventoryApp\Domain\Inventory\ValueObjects\Department;
use InventoryApp\Domain\Inventory\ValueObjects\LocationId;
use InventoryApp\Domain\Inventory\ValueObjects\Quantity;
use InventoryApp\Domain\Inventory\ValueObjects\SKU;
use PHPUnit\Framework\TestCase;

class PutawaySuggesterTest extends TestCase
{
    protected function setUp(): void
    {
        $capsule = new Capsule();
        $capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        $schema = Capsule::schema();
        $schema->create('catalog_variants', function (Blueprint $table) {
            $table->string('sku')->primary();
            $table->text('attributes')->nullable();
        });
        $schema->create('products', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('sku');
            $table->integer('weight_grams')->nullable();
            $table->float('volume_cubic_meters')->nullable();
        });
        $schema->create('product_locations', function (Blueprint $table) {
            $table->string('product_id');
            $table->string('location_id');
            $table->integer('stock_quantity');
        });
    }

    private function makeProduct(string $skuStr, ?int $weight = 1000, ?float $volume = 0.5): Product
    {
        return new Product(
            'prod-' . $skuStr,
            new SKU($skuStr),
            'Test Product',
            new Department('General'),
            new Quantity(10),
            1,
            $weight,
            $volume
        );
    }

    private function makeLocation(
        string $path,
        string $zone,
        string $aisle,
        int $maxWeight = 10000,
        float $maxVolume = 10.0
    ): WarehouseLocation {
        return new WarehouseLocation(
            new LocationId($path),
            'WH1',
            $zone,
            $aisle,
            'R01',
            'S01',
            'B01',
            $maxWeight,
            $maxVolume
        );
    }

    public function testThrowsOnNonPositiveQuantity(): void
    {
        $suggester = new PutawaySuggester(
            $this->createMock(ProductRepositoryInterface::class),
            $this->createMock(WarehouseLocationRepositoryInterface::class)
        );

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Quantity to put away must be positive.');
        $suggester->suggestPutaway(new SKU('SKU-100'), 0);
    }

    public function testThrowsWhenProductNotFound(): void
    {
        $productRepo = $this->createMock(ProductRepositoryInterface::class);
        $productRepo->method('findBySku')->willReturn(null);

        $suggester = new PutawaySuggester(
            $productRepo,
            $this->createMock(WarehouseLocationRepositoryInterface::class)
        );

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Product variant with SKU SKU-MISSING not found.');
        $suggester->suggestPutaway(new SKU('SKU-MISSING'), 5);
    }

    public function testThrowsWhenCatalogVariantNotFound(): void
    {
        $productRepo = $this->createMock(ProductRepositoryInterface::class);
        $productRepo->method('findBySku')->willReturn($this->makeProduct('SKU-NOVAR'));

        $suggester = new PutawaySuggester(
            $productRepo,
            $this->createMock(WarehouseLocationRepositoryInterface::class)
        );

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Product variant with SKU SKU-NOVAR not found.');
        $suggester->suggestPutaway(new SKU('SKU-NOVAR'), 5);
    }

    public function testReturnsEmptyWhenNoLocationsExist(): void
    {
        Capsule::table('catalog_variants')->insert([
            'sku' => 'SKU-EMPTY',
            'attributes' => json_encode([]),
        ]);

        $productRepo = $this->createMock(ProductRepositoryInterface::class);
        $productRepo->method('findBySku')->willReturn($this->makeProduct('SKU-EMPTY'));

        $locRepo = $this->createMock(WarehouseLocationRepositoryInterface::class);
        $locRepo->method('findAll')->willReturn([]);

        $suggester = new PutawaySuggester($productRepo, $locRepo);
        $this->assertSame([], $suggester->suggestPutaway(new SKU('SKU-EMPTY'), 5));
    }

    public function testScoresFastMovingTemperatureZoneAndSplitsAcrossBins(): void
    {
        Capsule::table('catalog_variants')->insert([
            'sku' => 'SKU-FAST',
            'attributes' => json_encode([
                'temperatureZone' => 'fast',
                'velocity' => 'fast-moving',
            ]),
        ]);

        // Seed existing occupancy in bin A so only 3 units (3000g) fit there
        Capsule::table('products')->insert([
            'id' => 'existing-prod',
            'sku' => 'EXISTING',
            'weight_grams' => 1000,
            'volume_cubic_meters' => 0.1,
        ]);
        Capsule::table('product_locations')->insert([
            'product_id' => 'existing-prod',
            'location_id' => 'WH1-FAST-A01-R01-S01-B01',
            'stock_quantity' => 7,
        ]);

        $productRepo = $this->createMock(ProductRepositoryInterface::class);
        $productRepo->method('findBySku')->willReturn($this->makeProduct('SKU-FAST', 1000, 0.5));

        $locRepo = $this->createMock(WarehouseLocationRepositoryInterface::class);
        $locRepo->method('findAll')->willReturn([
            // Hazmat bin should be excluded for non-hazmat product
            $this->makeLocation('WH1-HAZMAT-A01-R01-S01-B01', 'hazmat', 'A01', 50000, 50.0),
            // Wrong temperature zone excluded
            $this->makeLocation('WH1-COLD-A01-R01-S01-B01', 'cold', 'A01', 50000, 50.0),
            // Matching zone, far aisle (score 100 + 50 = 150)
            $this->makeLocation('WH1-FAST-A09-R01-S01-B01', 'fast', 'A09', 10000, 10.0),
            // Matching zone, prime aisle A01 (score 100 + 50 + 30 = 180), remaining weight = 3000g
            $this->makeLocation('WH1-FAST-A01-R01-S01-B01', 'fast', 'A01', 10000, 10.0),
        ]);

        $suggester = new PutawaySuggester($productRepo, $locRepo);
        $result = $suggester->suggestPutaway(new SKU('SKU-FAST'), 5);

        $this->assertCount(2, $result);
        $this->assertSame('WH1-FAST-A01-R01-S01-B01', $result[0]['locationId']);
        $this->assertSame(3, $result[0]['quantity']);
        $this->assertEquals(0, $result[0]['remainingWeightGrams']);

        $this->assertSame('WH1-FAST-A09-R01-S01-B01', $result[1]['locationId']);
        $this->assertSame(2, $result[1]['quantity']);
        $this->assertEquals(8000, $result[1]['remainingWeightGrams']);
    }

    public function testHazmatOnlyAllocatedToHazmatZone(): void
    {
        Capsule::table('catalog_variants')->insert([
            'sku' => 'SKU-HAZ',
            'attributes' => json_encode(['hazardClass' => 'FLAMMABLE']),
        ]);

        $productRepo = $this->createMock(ProductRepositoryInterface::class);
        $productRepo->method('findBySku')->willReturn($this->makeProduct('SKU-HAZ', 500, 0.2));

        $locRepo = $this->createMock(WarehouseLocationRepositoryInterface::class);
        $locRepo->method('findAll')->willReturn([
            $this->makeLocation('WH1-AMBIENT-A01-R01-S01-B01', 'ambient', 'A01', 10000, 10.0),
            $this->makeLocation('WH1-HAZMAT-A02-R01-S01-B01', 'hazmat', 'A02', 10000, 10.0),
        ]);

        $suggester = new PutawaySuggester($productRepo, $locRepo);
        $result = $suggester->suggestPutaway(new SKU('SKU-HAZ'), 4);

        $this->assertCount(1, $result);
        $this->assertSame('WH1-HAZMAT-A02-R01-S01-B01', $result[0]['locationId']);
        $this->assertSame(4, $result[0]['quantity']);
    }

    public function testThrowsWhenCapacityInsufficient(): void
    {
        Capsule::table('catalog_variants')->insert([
            'sku' => 'SKU-BIG',
            'attributes' => json_encode([]),
        ]);

        $productRepo = $this->createMock(ProductRepositoryInterface::class);
        $productRepo->method('findBySku')->willReturn($this->makeProduct('SKU-BIG', 5000, 2.0));

        $locRepo = $this->createMock(WarehouseLocationRepositoryInterface::class);
        $locRepo->method('findAll')->willReturn([
            // Too small to fit even 1 unit (weight 4000 < 5000)
            $this->makeLocation('WH1-GEN-A01-R01-S01-B01', 'general', 'A01', 4000, 10.0),
            // Fits 1 unit (weight 6000)
            $this->makeLocation('WH1-GEN-A02-R01-S01-B01', 'general', 'A02', 6000, 10.0),
        ]);

        $suggester = new PutawaySuggester($productRepo, $locRepo);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Insufficient warehouse capacity');
        $suggester->suggestPutaway(new SKU('SKU-BIG'), 3);
    }
}
