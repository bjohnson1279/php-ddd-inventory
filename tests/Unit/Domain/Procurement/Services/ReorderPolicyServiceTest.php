<?php

namespace Tests\Unit\Domain\Procurement\Services;

use PHPUnit\Framework\TestCase;
use InventoryApp\Domain\Procurement\Services\ReorderPolicyService;
use InventoryApp\Domain\Procurement\Repositories\ReorderPolicyRepositoryInterface;
use InventoryApp\Domain\Procurement\Repositories\PurchaseOrderRepositoryInterface;
use InventoryApp\Domain\Procurement\Services\ReorderPointForecaster;
use InventoryApp\Domain\Inventory\Repositories\ProductRepositoryInterface;
use InventoryApp\Domain\Inventory\Repositories\LedgerRepositoryInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use InventoryApp\Domain\Procurement\Aggregates\ReorderPolicy;
use InventoryApp\Domain\Inventory\ValueObjects\SKU;
use Exception;

class ReorderPolicyServiceTest extends TestCase
{
    private $reorderPolicyRepoMock;
    private $poRepoMock;
    private $eventDispatcherMock;
    private $forecasterMock;
    private $productRepoMock;
    private $ledgerRepoMock;
    private $service;

    protected function setUp(): void
    {
        $this->reorderPolicyRepoMock = $this->createMock(ReorderPolicyRepositoryInterface::class);
        $this->poRepoMock = $this->createMock(PurchaseOrderRepositoryInterface::class);
        $this->eventDispatcherMock = $this->createMock(EventDispatcherInterface::class);
        $this->forecasterMock = $this->createMock(ReorderPointForecaster::class);
        $this->productRepoMock = $this->createMock(ProductRepositoryInterface::class);
        $this->ledgerRepoMock = $this->createMock(LedgerRepositoryInterface::class);

        $this->service = new ReorderPolicyService(
            $this->reorderPolicyRepoMock,
            $this->poRepoMock,
            $this->eventDispatcherMock
        );
    }

    public function testEvaluatePoliciesContinuesWhenForecasterThrowsException()
    {
        $tenantId = 'tenant-123';
        $sku = new SKU('SKU-123');
        $policy = new ReorderPolicy('id-1', $sku, 'LOC-1', 10, 50, 5, true);

        $this->reorderPolicyRepoMock->expects($this->once())
            ->method('findAll')
            ->willReturn([$policy]);

        $this->forecasterMock->expects($this->once())
            ->method('forecastReorderPoint')
            ->willThrowException(new Exception("Forecasting failed"));

        $this->reorderPolicyRepoMock->expects($this->never())
            ->method('saveAll');

        $this->productRepoMock->expects($this->once())
            ->method('findBySkus')
            ->with([$sku])
            ->willReturn([]);

        // Redirect stderr to suppress the error_log output during the test
        $tmp = tmpfile();
        $prevStderr = ini_get('error_log');
        ini_set('error_log', stream_get_meta_data($tmp)['uri']);

        $results = $this->service->evaluatePolicies(
            $tenantId,
            $this->forecasterMock,
            $this->productRepoMock,
            $this->ledgerRepoMock
        );

        // Restore stderr
        ini_set('error_log', $prevStderr);
        fclose($tmp);

        $this->assertCount(1, $results);
        $this->assertEquals('SKU-123', $results[0]['sku']);
        $this->assertEquals(10, $results[0]['reorderPoint']);
    }

    public function testEvaluatePoliciesBulkSavesUpdatedPolicies()
    {
        $tenantId = 'tenant-123';
        $sku = new SKU('SKU-123');
        $policy = new ReorderPolicy('id-1', $sku, 'LOC-1', 10, 50, 5, true);

        $this->reorderPolicyRepoMock->expects($this->once())
            ->method('findAll')
            ->willReturn([$policy]);

        $this->forecasterMock->expects($this->once())
            ->method('forecastReorderPoint')
            ->willReturn(25);

        $this->productRepoMock->expects($this->once())
            ->method('findBySkus')
            ->with([$sku])
            ->willReturn([]);

        $this->reorderPolicyRepoMock->expects($this->once())
            ->method('saveAll')
            ->with($this->callback(function (array $policies) use ($policy) {
                return count($policies) === 1
                    && $policies[0] === $policy
                    && $policies[0]->reorderPoint === 25;
            }));

        $results = $this->service->evaluatePolicies(
            $tenantId,
            $this->forecasterMock,
            $this->productRepoMock,
            $this->ledgerRepoMock
        );

        $this->assertCount(1, $results);
        $this->assertEquals('SKU-123', $results[0]['sku']);
        $this->assertEquals(25, $results[0]['reorderPoint']);
    }

    private function policyBelowReorderPoint(): ReorderPolicy
    {
        $policy = new ReorderPolicy('p-1', new SKU('SKU-1'), 'loc-1', 5, 20, 2);
        $this->reorderPolicyRepoMock->method('findBySkuAndLocation')->willReturn($policy);
        return $policy;
    }

    public function testCheckPolicyWritesTheDraftPoToTheGivenTenant(): void
    {
        $this->policyBelowReorderPoint();
        $this->poRepoMock->method('findActiveByTenant')->with('tenant-42')->willReturn([]);
        $this->poRepoMock->expects($this->once())->method('save')
            ->with($this->callback(fn ($po) => $po->tenantId === 'tenant-42'));

        $this->service->checkPolicy('SKU-1', 'loc-1', 1, 'tenant-42');
    }

    public function testCheckPolicyFallsBackToTheAuthenticatedTenantNotADefault(): void
    {
        $this->policyBelowReorderPoint();
        $saved = $_SERVER['auth.tenant_id'] ?? null;
        $_SERVER['auth.tenant_id'] = 'tenant-from-token';
        try {
            $this->poRepoMock->method('findActiveByTenant')->with('tenant-from-token')->willReturn([]);
            $this->poRepoMock->expects($this->once())->method('save')
                ->with($this->callback(fn ($po) => $po->tenantId === 'tenant-from-token'));

            $this->service->checkPolicy('SKU-1', 'loc-1', 1);
        } finally {
            if ($saved === null) {
                unset($_SERVER['auth.tenant_id']);
            } else {
                $_SERVER['auth.tenant_id'] = $saved;
            }
        }
    }

    public function testCheckPolicyWritesNoDraftPoWithoutATenant(): void
    {
        $this->policyBelowReorderPoint();
        $saved = $_SERVER['auth.tenant_id'] ?? null;
        unset($_SERVER['auth.tenant_id']);
        try {
            $this->eventDispatcherMock->expects($this->once())->method('dispatch');
            $this->poRepoMock->expects($this->never())->method('findActiveByTenant');
            $this->poRepoMock->expects($this->never())->method('save');

            $this->service->checkPolicy('SKU-1', 'loc-1', 1);
        } finally {
            if ($saved !== null) {
                $_SERVER['auth.tenant_id'] = $saved;
            }
        }
    }
}
