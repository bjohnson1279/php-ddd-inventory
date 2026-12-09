<?php

declare(strict_types=1);

namespace Tests\Unit;

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use InventoryApp\Infrastructure\Http\Controllers\CycleCountController;
use InventoryApp\Infrastructure\Http\Controllers\Phase15To19Controller;
use InventoryApp\Infrastructure\Http\Controllers\SidecarIntelligenceController;
use InventoryApp\Infrastructure\Http\Controllers\SupplierPortalController;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Support\UsesInMemorySqlite;

class Phase11To19ParityControllersTest extends TestCase
{
    use UsesInMemorySqlite;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemorySqlite();
    }

    protected function tearDown(): void
    {
        $this->restoreCapsuleState();
        parent::tearDown();
    }

    public function testCycleCountControllerPersistsStartsListsAndSubmits(): void
    {
        Capsule::schema()->create('products', function (Blueprint $table) {
            $table->string('id', 64)->primary();
            $table->string('tenant_id', 64);
            $table->string('sku', 64);
        });
        Capsule::schema()->create('product_locations', function (Blueprint $table) {
            $table->string('product_id', 64);
            $table->string('location_id', 64);
            $table->integer('stock_quantity')->default(0);
        });
        Capsule::table('products')->insert(['id' => 'p-1', 'tenant_id' => 't1', 'sku' => 'SKU-1']);
        Capsule::table('product_locations')->insert(['product_id' => 'p-1', 'location_id' => 'default', 'stock_quantity' => 5]);

        $controller = new CycleCountController();

        $started = $controller->start('t1', ['name' => 'Q4 Blind Audit', 'abcClass' => 'A', 'zone' => 'Z1', 'isBlindCount' => true]);
        $this->assertSame(201, $started->getStatusCode());
        $startedBody = json_decode($started->getContent(), true);
        $this->assertSame('PENDING', $startedBody['status']);
        $this->assertTrue($startedBody['isBlindCount']);

        $listed = $controller->list('t1');
        $this->assertSame(200, $listed->getStatusCode());
        $listBody = json_decode($listed->getContent(), true);
        $this->assertCount(1, $listBody);
        $this->assertSame($startedBody['id'], $listBody[0]['id']);

        $submitted = $controller->submit('t1', [
            'id' => $startedBody['id'],
            'countedLines' => [['sku' => 'SKU-1', 'countedQuantity' => 14, 'locationId' => 'default']],
        ]);
        $this->assertSame(200, $submitted->getStatusCode());
        $subBody = json_decode($submitted->getContent(), true);
        $this->assertSame('COMPLETED', $subBody['status']);
        $this->assertSame(1, $subBody['updatedSkus']);

        $updatedStock = Capsule::table('product_locations')->where('product_id', 'p-1')->value('stock_quantity');
        $this->assertSame(14, (int)$updatedStock);

        $listedAfter = json_decode($controller->list('t1')->getContent(), true);
        $this->assertSame('COMPLETED', $listedAfter[0]['status']);
    }

    public function testCycleCountControllerScopesEveryOperationToAuthenticatedTenant(): void
    {
        Capsule::schema()->create('products', function (Blueprint $table) {
            $table->string('id', 64)->primary();
            $table->string('tenant_id', 64);
            $table->string('sku', 64);
        });
        Capsule::schema()->create('product_locations', function (Blueprint $table) {
            $table->string('product_id', 64);
            $table->string('location_id', 64);
            $table->integer('stock_quantity')->default(0);
        });
        Capsule::table('products')->insert([
            ['id' => 'p-t1', 'tenant_id' => 't1', 'sku' => 'SKU-1'],
            ['id' => 'p-sys', 'tenant_id' => 'system', 'sku' => 'SKU-SYS'],
        ]);
        Capsule::table('product_locations')->insert([
            ['product_id' => 'p-t1', 'location_id' => 'default', 'stock_quantity' => 5],
            ['product_id' => 'p-sys', 'location_id' => 'default', 'stock_quantity' => 9],
        ]);
        $controller = new CycleCountController();

        // A body tenantId naming another tenant is refused and writes nothing.
        $spoofed = $controller->start('t1', ['tenantId' => 't2', 'name' => 'Spoof']);
        $this->assertSame(403, $spoofed->getStatusCode());
        $this->assertSame([], json_decode($controller->list('t2')->getContent(), true));
        $this->assertSame([], json_decode($controller->list('t1')->getContent(), true));

        // A matching body tenantId is accepted; the stored tenant is the authenticated one.
        $started = json_decode($controller->start('t1', ['tenantId' => 't1', 'name' => 'Real'])->getContent(), true);
        $this->assertSame('t1', $started['tenantId']);

        // Another tenant can neither see nor submit t1's count, and stock is untouched.
        $this->assertSame([], json_decode($controller->list('t2')->getContent(), true));
        $crossSubmit = $controller->submit('t2', [
            'id' => $started['id'],
            'countedLines' => [['sku' => 'SKU-1', 'countedQuantity' => 0]],
        ]);
        $this->assertSame(404, $crossSubmit->getStatusCode());
        $this->assertSame(5, (int)Capsule::table('product_locations')->where('product_id', 'p-t1')->value('stock_quantity'));

        // Submitting without a count no longer rewrites stock.
        $this->assertSame(400, $controller->submit('t1', ['countedLines' => [['sku' => 'SKU-1', 'countedQuantity' => 1]]])->getStatusCode());
        $this->assertSame(5, (int)Capsule::table('product_locations')->where('product_id', 'p-t1')->value('stock_quantity'));

        // A tenant's count cannot rewrite the shared 'system' catalog's stock.
        $ok = json_decode($controller->submit('t1', [
            'id' => $started['id'],
            'countedLines' => [['sku' => 'SKU-SYS', 'countedQuantity' => 0], ['sku' => 'SKU-1', 'countedQuantity' => 7]],
        ])->getContent(), true);
        $this->assertSame(1, $ok['updatedSkus']);
        $this->assertSame(9, (int)Capsule::table('product_locations')->where('product_id', 'p-sys')->value('stock_quantity'));
        $this->assertSame(7, (int)Capsule::table('product_locations')->where('product_id', 'p-t1')->value('stock_quantity'));

        // A completed count cannot be replayed.
        $this->assertSame(409, $controller->submit('t1', ['id' => $started['id'], 'countedLines' => []])->getStatusCode());
    }

    public function testSupplierPortalControllerPersistsListsDeliversAndValidates(): void
    {
        $controller = new SupplierPortalController();

        $bad = $controller->submitASN('t1', []);
        $this->assertSame(400, $bad->getStatusCode());

        $created = $controller->submitASN('t1', [
            'supplierId' => 'sup-1',
            'asnNumber' => 'ASN-777',
            'expectedDelivery' => '2026-12-20T00:00:00Z',
            'lineItemsJson' => json_encode([['sku' => 'SKU-1', 'quantity' => 50]]),
        ]);
        $this->assertSame(201, $created->getStatusCode());
        $createdBody = json_decode($created->getContent(), true);
        $this->assertSame('SUBMITTED', $createdBody['status']);
        $this->assertSame(1, $createdBody['itemCount']);

        $list = json_decode($controller->listASNs('t1', 'sup-1')->getContent(), true);
        $this->assertCount(1, $list);
        $this->assertSame('ASN-777', $list[0]['asnNumber']);

        $missing = $controller->deliverASN('t1', 'does-not-exist');
        $this->assertSame(404, $missing->getStatusCode());

        $delivered = $controller->deliverASN('t1', $createdBody['id']);
        $this->assertSame(200, $delivered->getStatusCode());
        $delBody = json_decode($delivered->getContent(), true);
        $this->assertSame('DELIVERED', $delBody['status']);
    }

    public function testSidecarIntelligenceControllerProxiesAndFallsBack(): void
    {
        $calls = [];
        $proxying = new SidecarIntelligenceController(function (string $method, string $url, ?array $payload) use (&$calls) {
            $calls[] = [$method, $url, $payload];
            if (str_contains($url, '/simulate-warehouse')) {
                return ['scenarioId' => 'SIM-SIDECAR', 'throughputPerHour' => 250];
            }
            if (str_contains($url, '/copilot/query')) {
                return ['intent' => 'SIDECAR', 'insights' => 'Proxied'];
            }
            return ['tenantId' => 't1', 'totalEmissionsCo2eKg' => 123.4];
        });

        $sim = json_decode($proxying->simulateDigitalTwin(['orderWaveCount' => 4, 'activePickersCount' => 5])->getContent(), true);
        $this->assertSame('SIM-SIDECAR', $sim['scenarioId']);

        $cop = json_decode($proxying->queryCopilot('t1', ['query' => 'stock risk'])->getContent(), true);
        $this->assertSame('SIDECAR', $cop['intent']);

        $esg = json_decode($proxying->emissionsReport('t1')->getContent(), true);
        $this->assertSame(123.4, $esg['totalEmissionsCo2eKg']);
        $this->assertCount(3, $calls);

        $fallingBack = new SidecarIntelligenceController(function () {
            throw new \RuntimeException('sidecar unreachable');
        });
        $simFb = json_decode($fallingBack->simulateDigitalTwin(['orderWaveCount' => 4, 'activePickersCount' => 10])->getContent(), true);
        $this->assertSame('local_fallback', $simFb['source']);
        $this->assertSame(100, $simFb['totalOrdersProcessed']);

        $copFb = json_decode($fallingBack->queryCopilot('t1', ['query' => 'hello'])->getContent(), true);
        $this->assertSame('local_fallback', $copFb['source']);

        $esgFb = json_decode($fallingBack->emissionsReport('t1')->getContent(), true);
        $this->assertSame('local_fallback', $esgFb['source']);
    }

    public function testPhase15To19ControllerCoversAgingIntercompanyBillingYieldAndLabor(): void
    {
        Capsule::schema()->create('cost_layers', function (Blueprint $table) {
            $table->string('id', 64)->primary();
            $table->string('tenant_id', 64);
            $table->integer('remaining_quantity');
            $table->integer('unit_cost_cents');
            $table->string('received_at', 64);
        });
        Capsule::table('cost_layers')->insert([
            'id' => 'cl-1',
            'tenant_id' => 't1',
            'remaining_quantity' => 25,
            'unit_cost_cents' => 800,
            'received_at' => (new \DateTimeImmutable('-210 days'))->format(DATE_ATOM),
        ]);

        $controller = new Phase15To19Controller();

        $aging = json_decode($controller->analyzeAging('t1', ['sku' => 'SKU-OLD', 'locationId' => 'WH-1'])->getContent(), true);
        $this->assertTrue($aging['isDeadStock']);
        $this->assertSame(25, $aging['currentQuantity']);
        $this->assertSame(20000, $aging['lockedCapitalCents']);

        $ic = json_decode($controller->consolidatedIntercompany('t1', [])->getContent(), true);
        $this->assertSame(1, $ic['transferCount']);
        $this->assertSame(0, $ic['consolidatedRevenueCents']);

        $billing = json_decode($controller->evaluateBillingOverages('t1', [
            'apiRequestsCount' => 150000,
            'includedApiRequestsPerMonth' => 100000,
            'activeSkusCount' => 12000,
            'maxActiveSkus' => 10000,
        ])->getContent(), true);
        $this->assertSame(2, $billing['overageCount']);

        $badYield = $controller->recommendMarkdown([]);
        $this->assertSame(400, $badYield->getStatusCode());

        $md = json_decode($controller->recommendMarkdown([
            'metrics' => ['sku' => 'SKU-Y1', 'daysInInventory' => 30, 'daysUntilExpiration' => 5, 'historicalDailyDemand' => 2, 'currentStockQuantity' => 50],
            'profile' => ['sku' => 'SKU-Y1', 'basePriceCents' => 5000, 'holdingCostPerDayCents' => 50, 'minFloorPriceCents' => 2000],
        ])->getContent(), true);
        $this->assertSame(2000, $md['recommendation']['recommendedPriceCents']);

        $noMd = json_decode($controller->recommendMarkdown([
            'metrics' => ['sku' => 'SKU-Y2', 'daysInInventory' => 0, 'daysUntilExpiration' => null, 'historicalDailyDemand' => 5, 'currentStockQuantity' => 10],
            'profile' => ['sku' => 'SKU-Y2', 'basePriceCents' => 5000, 'holdingCostPerDayCents' => 0, 'minFloorPriceCents' => 2000],
        ])->getContent(), true);
        $this->assertNull($noMd['recommendation']);

        $badKpi = $controller->calculateLaborKpi([]);
        $this->assertSame(400, $badKpi->getStatusCode());

        $kpi = json_decode($controller->calculateLaborKpi([
            'operatorId' => 'op-1',
            'targetDate' => '2026-12-01T00:00:00Z',
            'totalPicks' => 400,
            'hoursWorked' => 8,
            'accurateCounts' => 19,
            'totalCounts' => 20,
            'distanceMeters' => 1200,
        ])->getContent(), true);
        $this->assertEquals(50.0, $kpi['actualPicksPerHour']);
        $this->assertEquals(95.0, $kpi['cycleCountAccuracyPercent']);

        $staff = json_decode($controller->predictStaffing([
            'targetDate' => '2026-12-01T00:00:00Z',
            'projectedInboundVolume' => 400,
            'projectedOutboundVolume' => 600,
            'averageOperatorTargetPicks' => 50,
        ])->getContent(), true);
        $this->assertSame(3, $staff['recommendedHeadcount']);
    }
}
