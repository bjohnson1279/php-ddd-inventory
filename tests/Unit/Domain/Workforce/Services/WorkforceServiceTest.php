<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Workforce\Services;

use DateTimeImmutable;
use InventoryApp\Domain\Workforce\Entities\TaskPerformance;
use InventoryApp\Domain\Workforce\Entities\WarehouseOperator;
use InventoryApp\Domain\Workforce\Repositories\WorkforceRepositoryInterface;
use InventoryApp\Domain\Workforce\Services\WorkforceService;
use PHPUnit\Framework\TestCase;

class WorkforceServiceTest extends TestCase
{
    public function testGetOrCreateOperatorReturnsExistingOperator(): void
    {
        $existing = new WarehouseOperator(
            'op-1',
            'user-1',
            'tenant-1',
            45.0,
            12.0,
            99.5,
            new DateTimeImmutable(),
            new DateTimeImmutable()
        );

        $repo = $this->createMock(WorkforceRepositoryInterface::class);
        $repo->expects($this->once())->method('getOperatorByUserId')->with('user-1')->willReturn($existing);
        $repo->expects($this->never())->method('saveOperator');

        $service = new WorkforceService($repo);
        $this->assertSame($existing, $service->getOrCreateOperator('user-1', 'tenant-1'));
    }

    public function testGetOrCreateOperatorCreatesAndSavesNewOperator(): void
    {
        $repo = $this->createMock(WorkforceRepositoryInterface::class);
        $repo->expects($this->once())->method('getOperatorByUserId')->with('user-2')->willReturn(null);
        $repo->expects($this->once())->method('saveOperator')->with($this->callback(function (WarehouseOperator $op) {
            return $op->getUserId() === 'user-2' && $op->getTenantId() === 'tenant-1';
        }));

        $service = new WorkforceService($repo);
        $created = $service->getOrCreateOperator('user-2', 'tenant-1');
        $this->assertSame('user-2', $created->getUserId());
    }

    public function testLogTaskPerformanceSavesPerformanceRecord(): void
    {
        $repo = $this->createMock(WorkforceRepositoryInterface::class);
        $repo->expects($this->once())->method('saveTaskPerformance')->with($this->isInstanceOf(TaskPerformance::class));

        $service = new WorkforceService($repo);
        $service->logTaskPerformance('op-1', 'tenant-1', 'PICK', 'loc-1', 42, 18.5);
    }
}
