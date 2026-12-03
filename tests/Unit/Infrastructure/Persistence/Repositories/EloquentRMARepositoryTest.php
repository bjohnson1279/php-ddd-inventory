<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Persistence\Repositories;

use DateTimeImmutable;
use InventoryApp\Domain\Identity\ValueObjects\TenantId;
use InventoryApp\Domain\Inventory\ValueObjects\LocationId;
use InventoryApp\Domain\Returns\Aggregates\RMA;
use InventoryApp\Domain\Returns\Entities\RMAItem;
use InventoryApp\Domain\Returns\Enums\RMADisposition;
use InventoryApp\Domain\Returns\Enums\RMAItemStatus;
use InventoryApp\Domain\Returns\Enums\RMAStatus;
use InventoryApp\Infrastructure\Persistence\Repositories\EloquentRMARepository;
use InventoryApp\Infrastructure\Persistence\SqliteSetup;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Support\UsesInMemorySqlite;

class EloquentRMARepositoryTest extends TestCase
{
    use UsesInMemorySqlite;

    private EloquentRMARepository $repo;

    protected function setUp(): void
    {
        $capsule = $this->bootInMemorySqlite();
        require_once __DIR__ . '/../../../../../src/Infrastructure/Persistence/sqlite_setup.php';
        SqliteSetup::createSchema($capsule->getConnection());
        $this->repo = new EloquentRMARepository();
    }

    protected function tearDown(): void
    {
        $this->restoreCapsuleState();
    }

    public function testSaveFindByIdFindByNumberAndFindAllByTenant(): void
    {
        $this->assertNull($this->repo->findById('missing-id'));
        $this->assertNull($this->repo->findByNumber('RMA-404'));

        $uuid = '11111111-2222-3333-4444-555555555555';
        $rma1 = new RMA(
            $uuid,
            'RMA-1001',
            new TenantId('tenant-1'),
            'cust-1',
            new LocationId('LOC-1'),
            RMAStatus::Requested,
            [
                new RMAItem('item-non-uuid', 'var-1', 3, 1500, 1, RMAItemStatus::Pending, RMADisposition::Restock),
            ],
            new DateTimeImmutable('2026-06-01 10:00:00'),
            new DateTimeImmutable('2026-06-01 10:00:00')
        );
        $this->repo->save($rma1);

        // Non-UUID ID exercises deterministic UUID hashing
        $rma2 = new RMA(
            'rma-custom-key',
            'RMA-1002',
            new TenantId('tenant-1'),
            'cust-2',
            new LocationId('LOC-2'),
            RMAStatus::Authorized,
            [],
            new DateTimeImmutable('2026-06-02 10:00:00'),
            new DateTimeImmutable('2026-06-02 10:00:00')
        );
        $this->repo->save($rma2);

        $foundById = $this->repo->findById($uuid);
        $this->assertNotNull($foundById);
        $this->assertSame('RMA-1001', $foundById->getRmaNumber());
        $this->assertCount(1, $foundById->getItems());
        $this->assertSame(RMADisposition::Restock, $foundById->getItems()[0]->getDisposition());

        $foundByCustom = $this->repo->findById('rma-custom-key');
        $this->assertNotNull($foundByCustom);
        $this->assertSame('RMA-1002', $foundByCustom->getRmaNumber());

        $foundByNum = $this->repo->findByNumber('RMA-1001');
        $this->assertNotNull($foundByNum);
        $this->assertSame($uuid, $foundByNum->getId());

        $all = $this->repo->findAllByTenant('tenant-1');
        $this->assertCount(2, $all);
        $this->assertSame('RMA-1002', $all[0]->getRmaNumber());
        $this->assertSame([], $this->repo->findAllByTenant('tenant-other'));
    }
}
