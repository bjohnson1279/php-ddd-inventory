<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Http\Controllers;

use Illuminate\Database\Capsule\Manager as Capsule;
use InventoryApp\Infrastructure\Http\Controllers\CrdtReplicationController;
use InventoryApp\Infrastructure\Http\RequestInterface;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Support\UsesInMemorySqlite;

class CrdtReplicationControllerTest extends TestCase
{
    use UsesInMemorySqlite;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemorySqlite();
        Capsule::schema()->create('crdt_replica_states', function ($table) {
            $table->string('id')->primary();
            $table->string('tenant_id');
            $table->string('sku');
            $table->string('location_id');
            $table->text('increments');
            $table->text('decrements');
            $table->integer('version')->default(1);
            $table->timestamp('updated_at')->nullable();
        });
    }

    private function mockRequest(array $body = []): RequestInterface
    {
        $req = $this->createMock(RequestInterface::class);
        $req->method('validate')->willReturn($body);
        return $req;
    }

    public function testIncrementDecrementMergeReadbackAndIsolation(): void
    {
        $controller = new CrdtReplicationController();

        // Missing -> 404
        $r404 = $controller->getState($this->mockRequest(), 'tenant-alpha', 'SKU-1', 'loc-1');
        $this->assertSame(404, $r404->getStatusCode());

        // Non-positive amounts -> 400
        $this->assertSame(
            400,
            $controller->increment(
                $this->mockRequest(['sku' => 'SKU-1', 'locationId' => 'loc-1', 'regionId' => 'us-east', 'amount' => 0]),
                'tenant-alpha'
            )->getStatusCode()
        );
        $this->assertSame(
            400,
            $controller->decrement(
                $this->mockRequest(['sku' => 'SKU-1', 'locationId' => 'loc-1', 'regionId' => 'us-east', 'amount' => -1]),
                'tenant-alpha'
            )->getStatusCode()
        );

        // Increment +20
        $inc = $controller->increment(
            $this->mockRequest(['sku' => 'SKU-1', 'locationId' => 'loc-1', 'regionId' => 'us-east', 'amount' => 20]),
            'tenant-alpha'
        );
        $this->assertSame(200, $inc->getStatusCode());
        $this->assertSame(20, json_decode($inc->getContent(), true)['value']);

        // Decrement -5 -> 15
        $dec = $controller->decrement(
            $this->mockRequest(['sku' => 'SKU-1', 'locationId' => 'loc-1', 'regionId' => 'us-east', 'amount' => 5]),
            'tenant-alpha'
        );
        $this->assertSame(200, $dec->getStatusCode());
        $this->assertSame(15, json_decode($dec->getContent(), true)['value']);

        // Negative merge -> 400
        $this->assertSame(
            400,
            $controller->merge(
                $this->mockRequest([
                    'sku' => 'SKU-1',
                    'locationId' => 'loc-1',
                    'increments' => ['ap-1' => -2],
                    'decrements' => [],
                ]),
                'tenant-alpha'
            )->getStatusCode()
        );

        // Merge remote eu-west (+12, -2) + stale us-east (+10) -> 25
        $merged = $controller->merge(
            $this->mockRequest([
                'sku' => 'SKU-1',
                'locationId' => 'loc-1',
                'increments' => ['us-east' => 10, 'eu-west' => 12],
                'decrements' => ['eu-west' => 2],
            ]),
            'tenant-alpha'
        );
        $this->assertSame(200, $merged->getStatusCode());
        $mergedBody = json_decode($merged->getContent(), true);
        $this->assertSame(25, $mergedBody['value']);
        $this->assertSame(['us-east' => 20, 'eu-west' => 12], $mergedBody['increments']);

        // Readback & list & cross-tenant isolation
        $get = $controller->getState($this->mockRequest(), 'tenant-alpha', 'SKU-1', 'loc-1');
        $this->assertSame(200, $get->getStatusCode());
        $this->assertSame(25, json_decode($get->getContent(), true)['value']);

        $betaGet = $controller->getState($this->mockRequest(), 'tenant-beta', 'SKU-1', 'loc-1');
        $this->assertSame(404, $betaGet->getStatusCode());

        $list = $controller->listStates($this->mockRequest(), 'tenant-alpha');
        $this->assertSame(200, $list->getStatusCode());
        $this->assertCount(1, json_decode($list->getContent(), true)['states']);
    }
}
