<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Persistence\Repositories;

use DateTimeImmutable;
use InventoryApp\Domain\Identity\ValueObjects\TenantId;
use InventoryApp\Domain\Inventory\ValueObjects\LocationId;
use InventoryApp\Domain\Returns\Aggregates\QuarantineItem;
use InventoryApp\Domain\Returns\Enums\QuarantineStatus;
use InventoryApp\Infrastructure\Persistence\Repositories\InMemoryQuarantineRepository;
use PHPUnit\Framework\TestCase;

class InMemoryQuarantineRepositoryTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'php_quarantine_repo_' . uniqid();
    }

    protected function tearDown(): void
    {
        $file = $this->tmpDir . DIRECTORY_SEPARATOR . 'quarantine_items.json';
        if (file_exists($file)) {
            @unlink($file);
        }
        if (is_dir($this->tmpDir)) {
            @rmdir($this->tmpDir);
        }
    }

    public function testSaveInsertUpdateFindByIdAndFindAllByTenant(): void
    {
        $repo = new InMemoryQuarantineRepository($this->tmpDir);
        $created = new DateTimeImmutable('2026-12-01T10:00:00+00:00');

        $item1 = new QuarantineItem(
            'q-1',
            'var-1',
            5,
            'Damaged box',
            new LocationId('LOC-1'),
            new TenantId('tenant-a'),
            QuarantineStatus::Quarantined,
            $created,
            null
        );
        $item2 = new QuarantineItem(
            'q-2',
            'var-2',
            2,
            'Expired lot',
            new LocationId('LOC-2'),
            new TenantId('tenant-b'),
            QuarantineStatus::Quarantined,
            $created,
            null
        );

        $repo->save($item1);
        $repo->save($item2);

        $found = $repo->findById('q-1');
        $this->assertNotNull($found);
        $this->assertSame('q-1', $found->getId());
        $this->assertSame(5, $found->getQuantity());
        $this->assertNull($found->getResolvedAt());
        $this->assertNull($repo->findById('missing'));

        // Update existing item with resolved timestamp
        $resolvedAt = new DateTimeImmutable('2026-12-02T12:00:00+00:00');
        $updated = new QuarantineItem(
            'q-1',
            'var-1',
            5,
            'Damaged box',
            new LocationId('LOC-1'),
            new TenantId('tenant-a'),
            QuarantineStatus::Scrapped,
            $created,
            $resolvedAt
        );
        $repo->save($updated);

        $reloaded = $repo->findById('q-1');
        $this->assertSame(QuarantineStatus::Scrapped, $reloaded->getStatus());
        $this->assertNotNull($reloaded->getResolvedAt());

        $tenantAItems = $repo->findAllByTenant('tenant-a');
        $this->assertCount(1, $tenantAItems);
        $this->assertSame('q-1', $tenantAItems[0]->getId());
    }
}
