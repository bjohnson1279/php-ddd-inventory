<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Persistence\Repositories;

use InventoryApp\Domain\Inventory\Entities\WarehouseLocation;
use InventoryApp\Domain\Inventory\ValueObjects\LocationId;
use InventoryApp\Infrastructure\Persistence\Repositories\EloquentWarehouseLocationRepository;
use InventoryApp\Infrastructure\Persistence\SqliteSetup;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Support\UsesInMemorySqlite;

class EloquentWarehouseLocationRepositoryTest extends TestCase
{
    use UsesInMemorySqlite;

    private EloquentWarehouseLocationRepository $repo;

    protected function setUp(): void
    {
        $capsule = $this->bootInMemorySqlite();
        require_once __DIR__ . '/../../../../../src/Infrastructure/Persistence/sqlite_setup.php';
        SqliteSetup::createSchema($capsule->getConnection());
        $this->repo = new EloquentWarehouseLocationRepository();
    }

    protected function tearDown(): void
    {
        $this->restoreCapsuleState();
    }

    public function testSaveFindByIdFindByIdsFindAllAndDelete(): void
    {
        $this->assertNull($this->repo->findById(new LocationId('WH1-Z1-A1-R1-S1-B1')));
        $this->assertSame([], $this->repo->findByIds([]));

        $loc1 = new WarehouseLocation(new LocationId('WH1-Z1-A01-R01-S01-B01'), 'WH1', 'Z1', 'A01', 'R01', 'S01', 'B01', 10000, 5.0, 1, 2, 2, 3);
        $loc2 = new WarehouseLocation(new LocationId('WH1-Z2-A02-R01-S01-B01'), 'WH1', 'Z2', 'A02', 'R01', 'S01', 'B01', 20000, 8.0, 4, 5, 1, 1);

        $this->repo->save($loc1);
        $this->repo->save($loc2);

        $loaded = $this->repo->findById(new LocationId('WH1-Z1-A01-R01-S01-B01'));
        $this->assertNotNull($loaded);
        $this->assertSame('A01', $loaded->getAisle());
        $this->assertSame(1, $loaded->getGridX());
        $this->assertSame(3, $loaded->getHeight());

        $byIds = $this->repo->findByIds([
            new LocationId('WH1-Z1-A01-R01-S01-B01'),
            new LocationId('WH1-Z2-A02-R01-S01-B01'),
        ]);
        $this->assertCount(2, $byIds);
        $this->assertArrayHasKey('WH1-Z1-A01-R01-S01-B01', $byIds);

        $this->assertCount(2, $this->repo->findAll());

        $this->repo->delete(new LocationId('WH1-Z1-A01-R01-S01-B01'));
        $this->assertNull($this->repo->findById(new LocationId('WH1-Z1-A01-R01-S01-B01')));
        $this->assertCount(1, $this->repo->findAll());
    }
}
