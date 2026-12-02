<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\IoT;

use Illuminate\Database\Capsule\Manager as Capsule;
use InventoryApp\Domain\Inventory\Entities\LocationStock;
use InventoryApp\Domain\Inventory\Entities\Product;
use InventoryApp\Domain\Inventory\Repositories\ProductRepositoryInterface;
use InventoryApp\Domain\Inventory\ValueObjects\Department;
use InventoryApp\Domain\Inventory\ValueObjects\LocationId;
use InventoryApp\Domain\Inventory\ValueObjects\Quantity;
use InventoryApp\Domain\Inventory\ValueObjects\SKU;
use InventoryApp\Domain\Rfid\RfidScanProcessedEvent;
use InventoryApp\Domain\Rfid\RfidTag;
use InventoryApp\Domain\Rfid\RfidTagRepositoryInterface;
use InventoryApp\Domain\Serial\Aggregates\SerializedItem;
use InventoryApp\Domain\Serial\Enums\SerializedItemStatus;
use InventoryApp\Domain\Serial\Repositories\SerializedItemRepositoryInterface;
use InventoryApp\Domain\Serial\ValueObjects\SerialNumber;
use InventoryApp\Domain\Shared\Repositories\OutboxRepositoryInterface;
use InventoryApp\Infrastructure\IoT\RfidBulkScanWorker;
use InventoryApp\Infrastructure\Persistence\TenantConnectionPool;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;

class RfidBulkScanWorkerTest extends TestCase
{
    private Capsule $capsule;

    protected function setUp(): void
    {
        $this->capsule = new Capsule();
        $this->capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $this->capsule->setAsGlobal();
        $this->capsule->bootEloquent();
    }

    private function makeWorker(
        RfidTagRepositoryInterface $rfidRepo,
        SerializedItemRepositoryInterface $serialRepo,
        ProductRepositoryInterface $productRepo,
        OutboxRepositoryInterface $outboxRepo,
        EventDispatcherInterface $dispatcher
    ): RfidBulkScanWorker {
        return new RfidBulkScanWorker(
            'amqp://guest:guest@127.0.0.1:5672/',
            $rfidRepo,
            $serialRepo,
            $productRepo,
            $outboxRepo,
            $this->createMock(TenantConnectionPool::class),
            $this->capsule,
            $dispatcher
        );
    }

    public function testProcessScanBatchThrowsOnInvalidPayload(): void
    {
        $worker = $this->makeWorker(
            $this->createMock(RfidTagRepositoryInterface::class),
            $this->createMock(SerializedItemRepositoryInterface::class),
            $this->createMock(ProductRepositoryInterface::class),
            $this->createMock(OutboxRepositoryInterface::class),
            $this->createMock(EventDispatcherInterface::class)
        );

        $this->expectException(\InvalidArgumentException::class);
        $worker->processScanBatch(['tenantId' => 't1']);
    }

    public function testProcessScanBatchRelocatesMatchedTagAndDispatchesEvent(): void
    {
        $epcMatched = 'E2000017221101441890ABCD';
        $epcUnknown = 'E2000017221101441890FFFF';

        $tag = new RfidTag($epcMatched, 'SKU-RFID', new SerialNumber('SN-001'), 'INACTIVE', null, 'LOC-OLD');

        $serialItem = new SerializedItem(
            'si-1',
            'SKU-RFID',
            new SerialNumber('SN-001'),
            'tenant-1',
            'LOC-OLD',
            SerializedItemStatus::InStock
        );

        $product = new Product('prod-1', new SKU('SKU-RFID'), 'RFID Item', new Department('Electronics'));
        $product->loadLocationStock(new LocationStock(new LocationId('LOC-OLD'), new Quantity(5)));

        $rfidRepo = $this->createMock(RfidTagRepositoryInterface::class);
        $rfidRepo->method('findByEpcs')->willReturn([$tag]);
        $rfidRepo->expects($this->once())->method('save')->with('tenant-1', $tag);

        $serialRepo = $this->createMock(SerializedItemRepositoryInterface::class);
        $serialRepo->method('findBySerials')->willReturn(['sn-001' => $serialItem]);
        $serialRepo->expects($this->once())->method('save')->with($serialItem);

        $productRepo = $this->createMock(ProductRepositoryInterface::class);
        $productRepo->method('findBySkus')->willReturn(['SKU-RFID' => $product]);
        $productRepo->expects($this->once())->method('saveAll')->with([$product]);

        $outboxRepo = $this->createMock(OutboxRepositoryInterface::class);
        $outboxRepo->expects($this->once())->method('save')->with($this->isInstanceOf(RfidScanProcessedEvent::class));

        $capturedEvent = null;
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects($this->once())->method('dispatch')->willReturnCallback(function ($evt) use (&$capturedEvent) {
            $capturedEvent = $evt;
            return $evt;
        });

        $worker = $this->makeWorker($rfidRepo, $serialRepo, $productRepo, $outboxRepo, $dispatcher);

        ob_start();
        try {
            $worker->processScanBatch([
                'tenantId' => 'tenant-1',
                'locationId' => 'LOC-NEW',
                'tags' => [
                    ['epc' => strtolower($epcMatched)],
                    ['epc' => $epcUnknown],
                ],
            ]);
            $worker->stop();
        } finally {
            ob_end_clean();
        }

        $this->assertSame('LOC-NEW', $tag->lastLocation);
        $this->assertSame('ACTIVE', $tag->status);
        $this->assertSame('LOC-NEW', $serialItem->locationId());
        $this->assertSame(4, $product->getStockAt(new LocationId('LOC-OLD'))->getStockQuantity()->getValue());
        $this->assertSame(1, $product->getStockAt(new LocationId('LOC-NEW'))->getStockQuantity()->getValue());
        $this->assertInstanceOf(RfidScanProcessedEvent::class, $capturedEvent);
        $this->assertSame(1, $capturedEvent->matchedCount);
        $this->assertSame(1, $capturedEvent->unmatchedCount);
        $this->assertSame([$epcUnknown], $capturedEvent->unmatchedEpcs);
    }
}
