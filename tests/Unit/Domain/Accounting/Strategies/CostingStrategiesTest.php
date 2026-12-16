<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Accounting\Strategies;

use DateTimeImmutable;
use DomainException;
use InventoryApp\Domain\Accounting\Entities\InventoryCostLayer;
use InventoryApp\Domain\Accounting\Strategies\FifoCostingStrategy;
use InventoryApp\Domain\Accounting\Strategies\LifoCostingStrategy;
use PHPUnit\Framework\TestCase;

class CostingStrategiesTest extends TestCase
{
    private function makeLayers(): array
    {
        return [
            new InventoryCostLayer('l-2', 'var-1', 't-1', 5, 2000, new DateTimeImmutable('2026-02-01T00:00:00Z')),
            new InventoryCostLayer('l-1', 'var-1', 't-1', 5, 1000, new DateTimeImmutable('2026-01-01T00:00:00Z')),
        ];
    }

    public function testFifoCalculateAndConsumeLayers(): void
    {
        $strategy = new FifoCostingStrategy();
        $layers = $this->makeLayers();

        // 5 @ 1000 + 2 @ 2000 = 9000
        $calc = $strategy->calculateCost($layers, 7, 'var-1');
        $this->assertSame(9000, $calc->totalCostCents);

        [$consumedBreakdown, $affected] = $strategy->consumeLayers($layers, 7, 'var-1');
        $this->assertSame(9000, $consumedBreakdown->totalCostCents);
        $this->assertCount(2, $affected);
        $this->assertSame(0, $affected[0]->remainingQuantity());
        $this->assertSame(3, $affected[1]->remainingQuantity());
    }

    public function testFifoThrowsOnInsufficientLayers(): void
    {
        $strategy = new FifoCostingStrategy();
        $this->expectException(DomainException::class);
        $strategy->calculateCost($this->makeLayers(), 15, 'var-1');
    }

    public function testFifoConsumeThrowsOnInsufficientLayers(): void
    {
        $strategy = new FifoCostingStrategy();
        $this->expectException(DomainException::class);
        $strategy->consumeLayers($this->makeLayers(), 15, 'var-1');
    }

    public function testLifoCalculateAndConsumeLayers(): void
    {
        $strategy = new LifoCostingStrategy();
        $layers = $this->makeLayers();

        // 5 @ 2000 + 2 @ 1000 = 12000
        $calc = $strategy->calculateCost($layers, 7, 'var-1');
        $this->assertSame(12000, $calc->totalCostCents);

        [$consumedBreakdown, $affected] = $strategy->consumeLayers($layers, 7, 'var-1');
        $this->assertSame(12000, $consumedBreakdown->totalCostCents);
        $this->assertCount(2, $affected);
        $this->assertSame(0, $affected[0]->remainingQuantity());
        $this->assertSame(3, $affected[1]->remainingQuantity());
    }

    public function testLifoThrowsOnInsufficientLayers(): void
    {
        $strategy = new LifoCostingStrategy();
        $this->expectException(DomainException::class);
        $strategy->calculateCost($this->makeLayers(), 15, 'var-1');
    }

    public function testLifoConsumeThrowsOnInsufficientLayers(): void
    {
        $strategy = new LifoCostingStrategy();
        $this->expectException(DomainException::class);
        $strategy->consumeLayers($this->makeLayers(), 15, 'var-1');
    }
}
