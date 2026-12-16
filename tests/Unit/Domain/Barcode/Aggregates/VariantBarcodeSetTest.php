<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Barcode\Aggregates;

use DomainException;
use InventoryApp\Domain\Barcode\Aggregates\VariantBarcodeSet;
use InventoryApp\Domain\Barcode\Enums\BarcodeSource;
use InventoryApp\Domain\Barcode\Enums\BarcodeSymbology;
use InventoryApp\Domain\Barcode\ValueObjects\Barcode;
use InventoryApp\Infrastructure\Persistence\Repositories\InMemoryBarcodeRepository;
use PHPUnit\Framework\TestCase;

class VariantBarcodeSetTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'php_barcode_repo_' . uniqid();
    }

    protected function tearDown(): void
    {
        $file = $this->tmpDir . DIRECTORY_SEPARATOR . 'barcodes.json';
        if (file_exists($file)) {
            @unlink($file);
        }
        if (is_dir($this->tmpDir)) {
            @rmdir($this->tmpDir);
        }
    }

    public function testAssignPromoteRevokeAndEvents(): void
    {
        $set = new VariantBarcodeSet('var-1');
        $this->assertNull($set->primaryBarcode());

        $b1 = new Barcode(BarcodeSymbology::CODE_128, 'BC-001');
        $b2 = new Barcode(BarcodeSymbology::CODE_128, 'BC-002');

        $a1 = $set->assign($b1, BarcodeSource::Internal, false);
        $this->assertTrue($a1->isPrimary);
        $this->assertSame($a1->id, $set->primaryBarcode()->id);

        // Duplicate barcode throws
        try {
            $set->assign($b1, BarcodeSource::Internal);
            $this->fail('Expected DomainException on duplicate barcode');
        } catch (DomainException $e) {
            $this->assertStringContainsString('already assigned', $e->getMessage());
        }

        // Promote second barcode to primary
        $a2 = $set->assign($b2, BarcodeSource::Supplier, true);
        $this->assertTrue($a2->isPrimary);
        $this->assertSame($a2->id, $set->primaryBarcode()->id);
        $this->assertCount(2, $set->all());

        // Cannot revoke primary while others exist
        try {
            $set->revoke($a2->id);
            $this->fail('Expected DomainException when revoking primary with others present');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Cannot revoke primary', $e->getMessage());
        }

        // Revoke non-primary, then revoke remaining primary
        $set->revoke($a1->id);
        $this->assertCount(1, $set->all());
        $set->revoke($a2->id);
        $this->assertCount(0, $set->all());

        $events = $set->releaseEvents();
        $this->assertCount(4, $events);
        $this->assertSame([], $set->releaseEvents());

        $this->expectException(DomainException::class);
        $set->revoke('non-existent');
    }

    public function testInMemoryBarcodeRepositoryOperations(): void
    {
        $repo = new InMemoryBarcodeRepository($this->tmpDir);
        $b1 = new Barcode(BarcodeSymbology::CODE_128, 'SKU-BAR-1');
        $repo->registerAssignment('var-10', $b1, BarcodeSource::Internal, true);

        $this->assertSame('var-10', $repo->findVariantByBarcodeValue('sku-bar-1'));
        $this->assertSame('var-10', $repo->findSkuByBarcodeValue('SKU-BAR-1'));
        $this->assertNull($repo->findVariantByBarcodeValue('UNKNOWN'));

        // Duplicate registration throws
        try {
            $repo->registerAssignment('var-11', $b1, BarcodeSource::Internal);
            $this->fail('Expected DomainException on global duplicate');
        } catch (DomainException $e) {
            $this->assertStringContainsString('already registered', $e->getMessage());
        }

        $loaded = $repo->findSetForVariant('var-10');
        $this->assertCount(1, $loaded->all());

        $loaded->assign(new Barcode(BarcodeSymbology::CODE_128, 'SKU-BAR-2'), BarcodeSource::Supplier, false);
        $repo->saveSet($loaded);

        $reloaded = $repo->findSetForVariant('var-10');
        $this->assertCount(2, $reloaded->all());
    }
}
