<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Persistence\Repositories;

use Illuminate\Database\Capsule\Manager as Capsule;
use InventoryApp\Domain\Inventory\Entities\Product;
use InventoryApp\Domain\Inventory\Exceptions\ConcurrencyException;
use InventoryApp\Domain\Inventory\ValueObjects\Department;
use InventoryApp\Domain\Inventory\ValueObjects\LocationId;
use InventoryApp\Domain\Inventory\ValueObjects\Quantity;
use InventoryApp\Domain\Inventory\ValueObjects\SKU;
use InventoryApp\Infrastructure\Persistence\Repositories\EloquentProductRepository;
use InventoryApp\Infrastructure\Persistence\SqliteSetup;
use PHPUnit\Framework\TestCase;

class EloquentProductRepositoryTest extends TestCase
{
    private EloquentProductRepository $repo;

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

        require_once __DIR__ . '/../../../../../src/Infrastructure/Persistence/sqlite_setup.php';
        SqliteSetup::createSchema($capsule->getConnection());

        $this->repo = new EloquentProductRepository('tenant-1');
    }

    public function testSqliteSchemaCreatedAndProductCrudLifecycle(): void
    {
        $this->assertSame('tenant-1', $this->repo->getTenantId());
        $this->assertNull($this->repo->findById('missing'));
        $this->assertNull($this->repo->findBySku(new SKU('SKU-MISSING')));
        $this->assertSame([], $this->repo->findBySkus([]));
        $this->assertSame([], $this->repo->findByIds([]));

        $product = Product::create(
            'prod-1',
            new SKU('SKU-001'),
            'Widget Alpha',
            new Department('Hardware'),
            new LocationId('LOC-1'),
            new Quantity(25),
            new Quantity(5)
        );
        $this->repo->save($product);

        $foundById = $this->repo->findById('prod-1');
        $this->assertNotNull($foundById);
        $this->assertSame('SKU-001', $foundById->getSku()->getValue());
        $this->assertSame(25, $foundById->getStockAt(new LocationId('LOC-1'))->getStockQuantity()->getValue());
        $this->assertSame(2, $foundById->getVersionId());

        // Update existing product & existing location stock
        $foundById->receiveStockAt(new LocationId('LOC-1'), new Quantity(10), 'PO-2');
        $this->repo->save($foundById);

        $foundBySku = $this->repo->findBySku(new SKU('SKU-001'));
        $this->assertNotNull($foundBySku);
        $this->assertSame(35, $foundBySku->getStockAt(new LocationId('LOC-1'))->getStockQuantity()->getValue());
        $this->assertSame(3, $foundBySku->getVersionId());

        // Stale version triggers ConcurrencyException
        $stale = new Product('prod-1', new SKU('SKU-001'), 'Stale', new Department('Hardware'), new Quantity(5), 1);
        try {
            $this->repo->save($stale);
            $this->fail('Expected ConcurrencyException');
        } catch (ConcurrencyException $e) {
            $this->assertStringContainsString('Concurrency error', $e->getMessage());
        }

        // Bulk lookups
        $bySkus = $this->repo->findBySkus([new SKU('SKU-001')]);
        $this->assertArrayHasKey('SKU-001', $bySkus);

        $byIds = $this->repo->findByIds(['prod-1']);
        $this->assertArrayHasKey('prod-1', $byIds);

        // Delete
        $this->repo->delete($foundBySku);
        $this->assertNull($this->repo->findById('prod-1'));
    }

    public function testSaveAllInsertsAndUpdatesProductsAndLocations(): void
    {
        $this->repo->saveAll([]);

        $p1 = Product::create('p-a', new SKU('SKU-A'), 'Item A', new Department('Dept'), new LocationId('LOC-A'), new Quantity(10));
        $p2 = Product::create('p-b', new SKU('SKU-B'), 'Item B', new Department('Dept'), new LocationId('LOC-B'), new Quantity(20));

        $this->repo->saveAll([$p1, $p2]);

        $loaded = $this->repo->findByIds(['p-a', 'p-b']);
        $this->assertCount(2, $loaded);
        $this->assertSame(10, $loaded['p-a']->getStockAt(new LocationId('LOC-A'))->getStockQuantity()->getValue());
        $this->assertSame(20, $loaded['p-b']->getStockAt(new LocationId('LOC-B'))->getStockQuantity()->getValue());

        // Update existing location via saveAll
        $loaded['p-a']->receiveStockAt(new LocationId('LOC-A'), new Quantity(5), 'RESTOCK');
        $this->repo->saveAll([$loaded['p-a']]);

        $reloaded = $this->repo->findById('p-a');
        $this->assertSame(15, $reloaded->getStockAt(new LocationId('LOC-A'))->getStockQuantity()->getValue());
    }
}
