<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Http\Controllers;

use Exception;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use InventoryApp\Domain\Inventory\Entities\WarehouseLocation;
use InventoryApp\Domain\Inventory\Repositories\ProductRepositoryInterface;
use InventoryApp\Domain\Inventory\Repositories\WarehouseLocationRepositoryInterface;
use InventoryApp\Domain\Inventory\ValueObjects\LocationId;
use InventoryApp\Infrastructure\Http\Controllers\WarehouseLocationController;
use InventoryApp\Infrastructure\Http\RequestInterface;
use PHPUnit\Framework\TestCase;

class WarehouseLocationControllerTest extends TestCase
{
    private WarehouseLocationController $controller;

    protected function setUp(): void
    {
        $this->controller = new WarehouseLocationController();

        $capsule = new Capsule();
        $capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        $schema = Capsule::schema();
        $schema->create('locations', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('name');
            $table->string('type');
        });
        $schema->create('warehouse_locations', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('warehouse_id')->nullable();
            $table->string('aisle')->nullable();
            $table->integer('grid_x')->default(0);
            $table->integer('grid_y')->default(0);
        });
    }

    public function testSaveWithExplicitFieldsAndWithPath(): void
    {
        $req1 = $this->createMock(RequestInterface::class);
        $req1->method('query')->willReturn(null);
        $req1->method('validate')->willReturnOnConsecutiveCalls(
            ['maxWeightGrams' => 5000, 'maxVolumeCubicMeters' => 2.5, 'gridX' => 1, 'gridY' => 2, 'width' => 1, 'height' => 1],
            [],
            ['warehouseId' => 'WH1', 'zone' => 'Z1', 'aisle' => 'A1', 'rack' => 'R1', 'shelf' => 'S1', 'bin' => 'B1']
        );

        $repo = $this->createMock(WarehouseLocationRepositoryInterface::class);
        $repo->expects($this->exactly(2))->method('save');

        $res1 = $this->controller->save($req1, $repo);
        $this->assertSame(200, $res1->getStatusCode());
        $data1 = json_decode($res1->getContent(), true);
        $this->assertSame('WH1-Z1-A1-R1-S1-B1', $data1['location']['id']);

        $req2 = $this->createMock(RequestInterface::class);
        $req2->method('query')->with('path')->willReturn('WH2-COLD-A02-R02-S02-B02');
        $req2->method('validate')->willReturn([
            'maxWeightGrams' => 8000,
            'maxVolumeCubicMeters' => 4.0,
        ]);

        $res2 = $this->controller->save($req2, $repo);
        $this->assertSame(200, $res2->getStatusCode());
        $data2 = json_decode($res2->getContent(), true);
        $this->assertSame('WH2-COLD-A02-R02-S02-B02', $data2['location']['id']);
    }

    public function testListAndDeleteAndErrorHandling(): void
    {
        $loc = new WarehouseLocation(new LocationId('WH1-Z1-A1-R1-S1-B1'), 'WH1', 'Z1', 'A1', 'R1', 'S1', 'B1', 5000, 2.0, 3, 4);

        $repo = $this->createMock(WarehouseLocationRepositoryInterface::class);
        $repo->method('findAll')->willReturn([$loc]);
        $repo->expects($this->once())->method('delete');

        $req = $this->createMock(RequestInterface::class);

        $listRes = $this->controller->list($req, $repo);
        $this->assertSame(200, $listRes->getStatusCode());
        $listData = json_decode($listRes->getContent(), true);
        $this->assertCount(1, $listData);
        $this->assertSame(3, $listData[0]['gridX']);

        $delRes = $this->controller->delete($req, 'WH1-Z1-A1-R1-S1-B1', $repo);
        $this->assertSame(200, $delRes->getStatusCode());

        // 400 on InvalidArgumentException
        $badRepo = $this->createMock(WarehouseLocationRepositoryInterface::class);
        $badRepo->method('findAll')->willThrowException(new \InvalidArgumentException('Bad input'));
        $res400 = $this->controller->list($req, $badRepo);
        $this->assertSame(400, $res400->getStatusCode());

        // 500 on generic Exception
        $errRepo = $this->createMock(WarehouseLocationRepositoryInterface::class);
        $errRepo->method('delete')->willThrowException(new Exception('DB offline'));
        $res500 = $this->controller->delete($req, 'WH1-Z1-A1-R1-S1-B1', $errRepo);
        $this->assertSame(500, $res500->getStatusCode());
    }

    public function testOptimizePickRouteSuggestPutawayAndSuggestSlotting(): void
    {
        $locRepo = $this->createMock(WarehouseLocationRepositoryInterface::class);
        $locRepo->method('findAll')->willReturn([]);

        // optimizePickRoute with non-array items -> 400
        $badReq = $this->createMock(RequestInterface::class);
        $badReq->method('validate')->willReturn(['items' => 'not-an-array']);
        $this->assertSame(400, $this->controller->optimizePickRoute($badReq, $locRepo)->getStatusCode());

        // optimizePickRoute with empty array -> 200
        $okReq = $this->createMock(RequestInterface::class);
        $okReq->method('validate')->willReturn(['items' => []]);
        $this->assertSame(200, $this->controller->optimizePickRoute($okReq, $locRepo)->getStatusCode());

        // suggestPutaway when product not found -> 500 (PutawaySuggester throws generic Exception)
        $prodRepo = $this->createMock(ProductRepositoryInterface::class);
        $prodRepo->method('findBySku')->willReturn(null);
        $putReq = $this->createMock(RequestInterface::class);
        $putReq->method('validate')->willReturn(['sku' => 'SKU-404', 'quantity' => 5]);
        $this->assertSame(500, $this->controller->suggestPutaway($putReq, $prodRepo, $locRepo)->getStatusCode());

        // suggestSlotting with empty warehouse_locations -> 200 []
        $slotReq = $this->createMock(RequestInterface::class);
        $slotRes = $this->controller->suggestSlotting($slotReq);
        $this->assertSame(200, $slotRes->getStatusCode());
        $this->assertSame([], json_decode($slotRes->getContent(), true));
    }
}
