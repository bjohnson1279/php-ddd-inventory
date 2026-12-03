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
use InventoryApp\Infrastructure\Persistence\Repositories\InMemoryRMARepository;
use PHPUnit\Framework\TestCase;

class InMemoryRMARepositoryTest extends TestCase
{
    private string $tempDir;
    private InMemoryRMARepository $repo;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'inmem_rma_' . uniqid('', true);
        $this->repo = new InMemoryRMARepository($this->tempDir);
    }

    protected function tearDown(): void
    {
        $file = $this->tempDir . DIRECTORY_SEPARATOR . 'rmas.json';
        if (file_exists($file)) {
            @unlink($file);
        }
        if (is_dir($this->tempDir)) {
            @rmdir($this->tempDir);
        }
    }

    public function testSaveUpdateAndLookupRmas(): void
    {
        $this->assertNull($this->repo->findById('missing'));
        $this->assertNull($this->repo->findByNumber('RMA-404'));

        $rma = new RMA(
            'rma-1',
            'RMA-500',
            new TenantId('t1'),
            'cust-1',
            new LocationId('LOC-1'),
            RMAStatus::Requested,
            [new RMAItem('ri-1', 'SKU-1', 2, 1000, 0, RMAItemStatus::Pending, null)],
            new DateTimeImmutable('2026-07-01T10:00:00+00:00'),
            new DateTimeImmutable('2026-07-01T10:00:00+00:00')
        );
        $this->repo->save($rma);

        // Update existing RMA (exercises update branch in save)
        $updated = new RMA(
            'rma-1',
            'RMA-500',
            new TenantId('t1'),
            'cust-1',
            new LocationId('LOC-1'),
            RMAStatus::Authorized,
            [new RMAItem('ri-1', 'SKU-1', 2, 1000, 2, RMAItemStatus::Received, RMADisposition::Restock)],
            new DateTimeImmutable('2026-07-01T10:00:00+00:00'),
            new DateTimeImmutable('2026-07-02T10:00:00+00:00')
        );
        $this->repo->save($updated);

        $byId = $this->repo->findById('rma-1');
        $this->assertNotNull($byId);
        $this->assertSame(RMAStatus::Authorized, $byId->getStatus());
        $this->assertSame(RMADisposition::Restock, $byId->getItems()[0]->getDisposition());

        $byNum = $this->repo->findByNumber('RMA-500');
        $this->assertNotNull($byNum);
        $this->assertSame('rma-1', $byNum->getId());

        $this->assertCount(1, $this->repo->findAllByTenant('t1'));
        $this->assertCount(0, $this->repo->findAllByTenant('t2'));
    }
}
