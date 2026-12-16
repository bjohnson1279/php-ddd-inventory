<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Inventory\Listeners;

use DateTimeImmutable;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use InventoryApp\Application\Inventory\Listeners\CreateCostLayerListener;
use InventoryApp\Domain\Accounting\Entities\InventoryCostLayer;
use InventoryApp\Domain\Accounting\Repositories\CostLayerRepositoryInterface;
use InventoryApp\Domain\Inventory\Events\OpeningBalancePosted;
use InventoryApp\Domain\Inventory\Events\StockReceived;
use InventoryApp\Domain\Inventory\ValueObjects\LocationId;
use InventoryApp\Domain\Inventory\ValueObjects\SKU;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

class CreateCostLayerListenerTest extends TestCase
{
    private $previousCapsule;
    private $previousResolver;

    protected function setUp(): void
    {
        $prop = new ReflectionProperty(Capsule::class, 'instance');
        $prop->setAccessible(true);
        $this->previousCapsule = $prop->getValue();
        $this->previousResolver = Model::getConnectionResolver();

        $capsule = new Capsule();
        $capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        Capsule::schema()->create('catalog_variants', function ($table) {
            $table->string('sku')->primary();
            $table->decimal('price', 10, 2);
        });
        Capsule::table('catalog_variants')->insert(['sku' => 'SKU-KNOWN', 'price' => 25.50]);
    }

    protected function tearDown(): void
    {
        $prop = new ReflectionProperty(Capsule::class, 'instance');
        $prop->setAccessible(true);
        $prop->setValue(null, $this->previousCapsule);
        if ($this->previousResolver !== null) {
            Model::setConnectionResolver($this->previousResolver);
        } else {
            Model::unsetConnectionResolver();
        }
    }

    public function testHandleStockReceivedCreatesCostLayerWithPreloadedAndFallbackPrices(): void
    {
        $saved = [];
        $repo = $this->createMock(CostLayerRepositoryInterface::class);
        $repo->method('save')->willReturnCallback(function (InventoryCostLayer $layer) use (&$saved) {
            $saved[] = $layer;
        });

        $listener = new CreateCostLayerListener($repo, 'tenant-1');
        $listener->preloadPrices(['SKU-KNOWN', 'SKU-UNKNOWN']);
        $listener->preloadPrices(['SKU-KNOWN']);

        $now = new DateTimeImmutable();
        $event1 = new StockReceived(new SKU('SKU-KNOWN'), new LocationId('LOC-1'), 10, 'PO-1', $now);
        $listener->handleStockReceived($event1);

        $event2 = new StockReceived(new SKU('SKU-UNKNOWN'), new LocationId('LOC-1'), 4, 'PO-2', $now);
        $listener->handleStockReceived($event2);

        $skipped = new StockReceived(new SKU('SKU-KNOWN'), new LocationId('LOC-1'), 5, 'PO-3', $now, true);
        $listener->handleStockReceived($skipped);

        $this->assertCount(2, $saved);
        $this->assertSame(2550, $saved[0]->unitCostCents);
        $this->assertSame(1000, $saved[1]->unitCostCents);
    }

    public function testHandleOpeningBalancePostedCreatesCostLayer(): void
    {
        $repo = $this->createMock(CostLayerRepositoryInterface::class);
        $repo->expects($this->once())->method('save')->with($this->callback(function (InventoryCostLayer $layer) {
            return $layer->variantId === 'SKU-OPEN'
                && $layer->tenantId === 'tenant-1'
                && $layer->originalQuantity === 20
                && $layer->unitCostCents === 1500
                && $layer->purchaseOrderId === 'ONBOARDING-onb-99';
        }));

        $listener = new CreateCostLayerListener($repo, 'tenant-1');
        $now = new DateTimeImmutable();
        $event = new OpeningBalancePosted('onb-99', 'SKU-OPEN', 20, 1500, 'LOC-1', $now, $now);
        $listener->handleOpeningBalancePosted($event);
    }
}
