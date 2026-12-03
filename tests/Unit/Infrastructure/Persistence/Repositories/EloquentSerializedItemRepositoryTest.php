<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Persistence\Repositories;

use DomainException;
use InventoryApp\Domain\Serial\Aggregates\SerializedItem;
use InventoryApp\Domain\Serial\Enums\SerializedItemStatus;
use InventoryApp\Domain\Serial\ValueObjects\SerialNumber;
use InventoryApp\Infrastructure\Persistence\Repositories\EloquentSerializedItemRepository;
use InventoryApp\Infrastructure\Persistence\SqliteSetup;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Support\UsesInMemorySqlite;

class EloquentSerializedItemRepositoryTest extends TestCase
{
    use UsesInMemorySqlite;

    private EloquentSerializedItemRepository $repo;

    protected function setUp(): void
    {
        $capsule = $this->bootInMemorySqlite();
        require_once __DIR__ . '/../../../../../src/Infrastructure/Persistence/sqlite_setup.php';
        SqliteSetup::createSchema($capsule->getConnection());
        $this->repo = new EloquentSerializedItemRepository();
    }

    protected function tearDown(): void
    {
        $this->restoreCapsuleState();
    }

    public function testSaveLookupBulkAndStatusCounts(): void
    {
        $this->assertFalse($this->repo->isRegistered(new SerialNumber('SN-100'), 't1'));
        $this->assertNull($this->repo->findById('si-404'));
        $this->assertSame([], $this->repo->findBySerials([], 't1'));

        $item1 = new SerializedItem('si-1', 'SKU-S1', new SerialNumber('SN-100'), 't1', 'LOC-1', SerializedItemStatus::Pending);
        $item1->receive('LOC-1', 'actor-1', 'PO-1');
        $this->repo->save($item1);

        $item2 = new SerializedItem('si-2', 'SKU-S1', new SerialNumber('SN-200'), 't1', 'LOC-1', SerializedItemStatus::Pending);
        $this->repo->save($item2);

        $this->assertTrue($this->repo->isRegistered(new SerialNumber('sn-100'), 't1'));

        $loaded = $this->repo->findBySerialOrFail(new SerialNumber('sn-100'), 't1');
        $this->assertSame('si-1', $loaded->id);
        $this->assertSame(SerializedItemStatus::InStock, $loaded->status());
        $this->assertCount(1, $loaded->history());

        $byId = $this->repo->findById('si-2');
        $this->assertNotNull($byId);
        $this->assertSame('SN-200', $byId->serialNumber->value);

        $bulk = $this->repo->findBySerials([new SerialNumber('SN-100'), new SerialNumber('SN-200')], 't1');
        $this->assertCount(2, $bulk);
        $this->assertArrayHasKey('sn-100', $bulk);
        $this->assertArrayHasKey('sn-200', $bulk);

        $this->assertCount(2, $this->repo->findByVariant('SKU-S1'));
        $this->assertCount(1, $this->repo->findByVariant('SKU-S1', SerializedItemStatus::InStock));
        $this->assertSame(1, $this->repo->countByStatus('SKU-S1', SerializedItemStatus::InStock));
        $this->assertSame(1, $this->repo->countByStatus('SKU-S1', SerializedItemStatus::Pending));

        $this->expectException(DomainException::class);
        $this->repo->findBySerialOrFail(new SerialNumber('SN-MISSING'), 't1');
    }
}
