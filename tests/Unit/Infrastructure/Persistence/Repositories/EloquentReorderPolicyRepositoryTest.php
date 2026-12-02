<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Persistence\Repositories;

use InventoryApp\Domain\Inventory\ValueObjects\SKU;
use InventoryApp\Domain\Procurement\Aggregates\ReorderPolicy;
use InventoryApp\Infrastructure\Persistence\Repositories\EloquentReorderPolicyRepository;
use InventoryApp\Infrastructure\Persistence\SqliteSetup;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Support\UsesInMemorySqlite;

class EloquentReorderPolicyRepositoryTest extends TestCase
{
    use UsesInMemorySqlite;

    private EloquentReorderPolicyRepository $repo;

    protected function setUp(): void
    {
        $capsule = $this->bootInMemorySqlite();
        require_once __DIR__ . '/../../../../../src/Infrastructure/Persistence/sqlite_setup.php';
        SqliteSetup::createSchema($capsule->getConnection());
        $this->repo = new EloquentReorderPolicyRepository();
    }

    protected function tearDown(): void
    {
        $this->restoreCapsuleState();
    }

    public function testSaveSaveAllAndQueryMethods(): void
    {
        $this->repo->saveAll([]);
        $this->assertNull($this->repo->findBySkuAndLocation(new SKU('SKU-404'), 'LOC-1'));
        $this->assertSame([], $this->repo->findBySkusAndLocation([], 'LOC-1'));

        $p1 = new ReorderPolicy('rp-1', new SKU('SKU-1'), 'LOC-1', 15, 50, 5, true);
        $this->repo->save($p1);

        $p2 = new ReorderPolicy('rp-2', new SKU('SKU-2'), 'LOC-1', 20, 100, 10, false);
        $p3 = new ReorderPolicy('rp-3', new SKU('SKU-3'), 'LOC-2', 5, 25, 2, true);
        $this->repo->saveAll([$p2, $p3]);

        $found = $this->repo->findBySkuAndLocation(new SKU('SKU-1'), 'LOC-1');
        $this->assertNotNull($found);
        $this->assertSame(15, $found->reorderPoint);
        $this->assertTrue($found->dynamicRopEnabled);

        $bulk = $this->repo->findBySkusAndLocation([new SKU('SKU-1'), new SKU('SKU-2')], 'LOC-1');
        $this->assertCount(2, $bulk);
        $this->assertArrayHasKey('SKU-1', $bulk);
        $this->assertArrayHasKey('SKU-2', $bulk);

        $this->assertCount(2, $this->repo->findAllByLocation('LOC-1'));
        $this->assertCount(3, $this->repo->findAll());
    }
}
