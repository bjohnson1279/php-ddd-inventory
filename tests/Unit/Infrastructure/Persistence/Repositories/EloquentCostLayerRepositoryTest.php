<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Persistence\Repositories;

use DateTimeImmutable;
use InventoryApp\Domain\Accounting\Entities\InventoryCostLayer;
use InventoryApp\Infrastructure\Persistence\Repositories\EloquentCostLayerRepository;
use InventoryApp\Infrastructure\Persistence\SqliteSetup;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Support\UsesInMemorySqlite;

class EloquentCostLayerRepositoryTest extends TestCase
{
    use UsesInMemorySqlite;

    private EloquentCostLayerRepository $repo;

    protected function setUp(): void
    {
        $capsule = $this->bootInMemorySqlite();
        require_once __DIR__ . '/../../../../../src/Infrastructure/Persistence/sqlite_setup.php';
        SqliteSetup::createSchema($capsule->getConnection());
        $this->repo = new EloquentCostLayerRepository('tenant-1');
    }

    protected function tearDown(): void
    {
        $this->restoreCapsuleState();
    }

    public function testSaveSaveBatchActiveLayersOrderingAndSerialLookups(): void
    {
        $this->repo->saveBatch([]);
        $this->assertSame([], $this->repo->findBySerials('var-1', []));
        $this->assertNull($this->repo->findBySerial('var-1', 'SN-404'));

        $l1 = new InventoryCostLayer('cl-1', 'var-1', 'tenant-1', 10, 500, new DateTimeImmutable('2026-01-01 10:00:00'), 'po-1');
        $l1->serialNumber = 'SN-1';
        $l1->lotNumber = 'LOT-A';
        $l1->expirationDate = new DateTimeImmutable('2026-12-01 00:00:00');
        $this->repo->save($l1);

        $l2 = new InventoryCostLayer('cl-2', 'var-1', 'tenant-1', 15, 600, new DateTimeImmutable('2026-02-01 10:00:00'), 'po-2');
        $l2->serialNumber = 'SN-2';
        $l2->expirationDate = new DateTimeImmutable('2026-08-01 00:00:00');

        $l3 = new InventoryCostLayer('cl-3', 'var-1', 'tenant-1', 5, 700, new DateTimeImmutable('2026-03-01 10:00:00'), 'po-3');
        $l3->setRemainingQuantity(0); // Depleted, should not appear in active layers

        $this->repo->saveBatch([$l2, $l3]);

        // FIFO (received_at ASC)
        $fifo = $this->repo->getActiveLayers('var-1', 'received_at ASC');
        $this->assertSame(['cl-1', 'cl-2'], array_map(fn($l) => $l->id, $fifo));

        // LIFO (received_at DESC)
        $lifo = $this->repo->getActiveLayers('var-1', 'received_at DESC');
        $this->assertSame(['cl-2', 'cl-1'], array_map(fn($l) => $l->id, $lifo));

        // FEFO (expiration_date ASC) -> cl-2 expires Aug before cl-1 Dec
        $fefo = $this->repo->getActiveLayers('var-1', 'expiration_date ASC');
        $this->assertSame(['cl-2', 'cl-1'], array_map(fn($l) => $l->id, $fefo));

        // Serial lookups
        $bySerial = $this->repo->findBySerial('var-1', 'SN-1');
        $this->assertNotNull($bySerial);
        $this->assertSame('LOT-A', $bySerial->lotNumber);

        $bySerials = $this->repo->findBySerials('var-1', ['SN-1', 'SN-2', 'SN-NONE']);
        $this->assertCount(2, $bySerials);
    }
}
