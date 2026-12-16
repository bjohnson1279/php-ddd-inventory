<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Persistence\Repositories;

use DateTimeImmutable;
use DomainException;
use InventoryApp\Domain\Inventory\Aggregates\StockOnboarding;
use InventoryApp\Infrastructure\Persistence\Repositories\InMemoryStockOnboardingRepository;
use PHPUnit\Framework\TestCase;

class InMemoryStockOnboardingRepositoryTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'php_onboarding_repo_' . uniqid();
    }

    protected function tearDown(): void
    {
        $file = $this->tmpDir . DIRECTORY_SEPARATOR . 'stock_onboardings.json';
        if (file_exists($file)) {
            @unlink($file);
        }
        if (is_dir($this->tmpDir)) {
            @rmdir($this->tmpDir);
        }
    }

    public function testSaveUpdateSubmitAndFindOrFail(): void
    {
        $repo = new InMemoryStockOnboardingRepository($this->tmpDir);
        $asOf = new DateTimeImmutable('2026-12-01T00:00:00+00:00');

        $onboarding = new StockOnboarding('onb-1', 'tenant-1', 'loc-1', $asOf);
        $onboarding->setItem('var-1', 10, 500);
        $repo->save($onboarding);

        $loaded = $repo->findOrFail('onb-1');
        $this->assertFalse($loaded->isSubmitted());
        $this->assertCount(1, $loaded->items());

        // Update and submit
        $loaded->setItem('var-2', 5, 1200);
        $loaded->submit();
        $repo->save($loaded);

        $reloaded = $repo->findOrFail('onb-1');
        $this->assertTrue($reloaded->isSubmitted());
        $this->assertCount(2, $reloaded->items());

        $this->expectException(DomainException::class);
        $repo->findOrFail('missing-id');
    }
}
