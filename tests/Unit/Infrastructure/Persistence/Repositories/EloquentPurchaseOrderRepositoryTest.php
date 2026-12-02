<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Persistence\Repositories;

use InventoryApp\Domain\Procurement\Aggregates\PurchaseOrder;
use InventoryApp\Domain\Procurement\Entities\PurchaseOrderItem;
use InventoryApp\Domain\Procurement\Enums\PurchaseOrderStatus;
use InventoryApp\Infrastructure\Persistence\Repositories\EloquentPurchaseOrderRepository;
use InventoryApp\Infrastructure\Persistence\SqliteSetup;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Support\UsesInMemorySqlite;

class EloquentPurchaseOrderRepositoryTest extends TestCase
{
    use UsesInMemorySqlite;

    private EloquentPurchaseOrderRepository $repo;

    protected function setUp(): void
    {
        $capsule = $this->bootInMemorySqlite();
        require_once __DIR__ . '/../../../../../src/Infrastructure/Persistence/sqlite_setup.php';
        SqliteSetup::createSchema($capsule->getConnection());
        $this->repo = new EloquentPurchaseOrderRepository();
    }

    protected function tearDown(): void
    {
        $this->restoreCapsuleState();
    }

    public function testSaveAndFindQueries(): void
    {
        $this->assertNull($this->repo->findById('po-404'));
        $this->assertNull($this->repo->findByNumber('PO-404'));

        $poActive = new PurchaseOrder(
            'po-1',
            'PO-2026-001',
            'vendor-1',
            'tenant-1',
            'LOC-1',
            PurchaseOrderStatus::Approved,
            [
                new PurchaseOrderItem('poi-1', 'SKU-1', 10, 2500, 0),
                new PurchaseOrderItem('poi-2', 'SKU-2', 5, 4000, 2),
            ]
        );
        $this->repo->save($poActive);

        $poClosed = new PurchaseOrder(
            'po-2',
            'PO-2026-002',
            'vendor-1',
            'tenant-1',
            'LOC-1',
            PurchaseOrderStatus::Received,
            [new PurchaseOrderItem('poi-3', 'SKU-3', 4, 1000, 4)]
        );
        $this->repo->save($poClosed);

        $byId = $this->repo->findById('po-1');
        $this->assertNotNull($byId);
        $this->assertSame('PO-2026-001', $byId->purchaseOrderNumber);
        $this->assertCount(2, $byId->getItems());

        $byNumber = $this->repo->findByNumber('PO-2026-002');
        $this->assertNotNull($byNumber);
        $this->assertSame('po-2', $byNumber->id);

        $this->assertCount(2, $this->repo->findAll());

        $active = $this->repo->findActiveByTenant('tenant-1');
        $this->assertCount(1, $active);
        $this->assertSame('po-1', $active[0]->id);
    }
}
