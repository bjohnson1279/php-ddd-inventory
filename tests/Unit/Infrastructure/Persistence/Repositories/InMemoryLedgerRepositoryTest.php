<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Persistence\Repositories;

use DateTimeImmutable;
use InventoryApp\Domain\Inventory\Entities\LedgerEntry;
use InventoryApp\Domain\Inventory\Enums\ReasonCode;
use InventoryApp\Infrastructure\Persistence\Repositories\InMemoryLedgerRepository;
use PHPUnit\Framework\TestCase;

class InMemoryLedgerRepositoryTest extends TestCase
{
    private string $tempDir;
    private InMemoryLedgerRepository $repo;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'inmem_ledger_' . uniqid('', true);
        $this->repo = new InMemoryLedgerRepository($this->tempDir);
    }

    protected function tearDown(): void
    {
        $file = $this->tempDir . DIRECTORY_SEPARATOR . 'ledger_entries.json';
        if (file_exists($file)) {
            @unlink($file);
        }
        if (is_dir($this->tempDir)) {
            @rmdir($this->tempDir);
        }
    }

    public function testAppendAndCurrentQuantity(): void
    {
        $this->assertSame(0, $this->repo->currentQuantity('SKU-1'));

        $this->repo->append(new LedgerEntry(
            'e1',
            'SKU-1',
            15,
            ReasonCode::PurchaseReceipt,
            'actor-1',
            'ref-1',
            new DateTimeImmutable('2026-01-01T10:00:00+00:00'),
            ['locationId' => 'WH-1']
        ));
        $this->repo->append(new LedgerEntry(
            'e2',
            'SKU-1',
            -4,
            ReasonCode::Sale,
            'actor-1',
            'ref-2',
            new DateTimeImmutable('2026-01-02T10:00:00+00:00'),
            ['locationId' => 'WH-1']
        ));
        $this->repo->append(new LedgerEntry(
            'e3',
            'SKU-2',
            7,
            ReasonCode::OpeningBalance,
            'actor-2',
            null,
            new DateTimeImmutable('2026-01-03T10:00:00+00:00'),
            ['locationId' => 'WH-2']
        ));

        $this->assertSame(11, $this->repo->currentQuantity('SKU-1'));
        $this->assertSame(7, $this->repo->currentQuantity('SKU-2'));
        $this->assertSame(
            ['SKU-1' => 11, 'SKU-2' => 7, 'SKU-MISSING' => 0],
            $this->repo->currentQuantities(['SKU-1', 'SKU-2', 'SKU-MISSING'])
        );
    }

    public function testAppendAllWithEmptyArrayIsNoOp(): void
    {
        $this->repo->appendAll([]);
        $this->assertSame(0, $this->repo->currentQuantity('SKU-1'));
    }

    public function testEntriesForWithAndWithoutLocationFilter(): void
    {
        $this->repo->appendAll([
            new LedgerEntry(
                'e1',
                'SKU-A',
                10,
                ReasonCode::PurchaseReceipt,
                'actor-1',
                'po-1',
                new DateTimeImmutable('2026-02-01T08:00:00+00:00'),
                ['locationId' => 'LOC-1']
            ),
            new LedgerEntry(
                'e2',
                'SKU-A',
                5,
                ReasonCode::Transfer,
                'actor-1',
                'tr-1',
                new DateTimeImmutable('2026-02-02T08:00:00+00:00'),
                ['locationId' => 'LOC-2']
            ),
            new LedgerEntry(
                'e3',
                'SKU-B',
                3,
                ReasonCode::PurchaseReceipt,
                'actor-1',
                null,
                new DateTimeImmutable('2026-02-03T08:00:00+00:00'),
                ['locationId' => 'LOC-1']
            ),
        ]);

        $allForA = $this->repo->entriesFor('SKU-A');
        $this->assertCount(2, $allForA);
        $this->assertSame('e1', $allForA[0]->id);
        $this->assertSame('e2', $allForA[1]->id);

        $loc1ForA = $this->repo->entriesFor('SKU-A', 'LOC-1');
        $this->assertCount(1, $loc1ForA);
        $this->assertSame('e1', $loc1ForA[0]->id);

        $this->assertCount(0, $this->repo->entriesFor('SKU-A', 'LOC-99'));
    }

    public function testEntriesForSkusAndLocationAndHasAnyEntries(): void
    {
        $this->repo->appendAll([
            new LedgerEntry(
                'e1',
                'SKU-A',
                10,
                ReasonCode::PurchaseReceipt,
                'actor-1',
                null,
                new DateTimeImmutable('2026-03-01T09:00:00+00:00'),
                ['locationId' => 'LOC-1']
            ),
            new LedgerEntry(
                'e2',
                'SKU-B',
                4,
                ReasonCode::PurchaseReceipt,
                'actor-1',
                null,
                new DateTimeImmutable('2026-03-02T09:00:00+00:00'),
                ['locationId' => 'LOC-1']
            ),
            new LedgerEntry(
                'e3',
                'SKU-A',
                2,
                ReasonCode::Adjustment,
                'actor-1',
                null,
                new DateTimeImmutable('2026-03-03T09:00:00+00:00'),
                ['locationId' => 'LOC-2']
            ),
            new LedgerEntry(
                'e4',
                'SKU-C',
                8,
                ReasonCode::PurchaseReceipt,
                'actor-1',
                null,
                new DateTimeImmutable('2026-03-04T09:00:00+00:00'),
                ['locationId' => 'LOC-1']
            ),
        ]);

        $entries = $this->repo->entriesForSkusAndLocation(['SKU-A', 'SKU-B'], 'LOC-1');
        $this->assertCount(2, $entries);
        $this->assertSame(['e1', 'e2'], array_map(fn($e) => $e->id, $entries));

        $this->assertTrue($this->repo->hasAnyEntries('SKU-A', 'LOC-1'));
        $this->assertTrue($this->repo->hasAnyEntries('SKU-A', 'LOC-2'));
        $this->assertFalse($this->repo->hasAnyEntries('SKU-A', 'LOC-99'));
        $this->assertFalse($this->repo->hasAnyEntries('SKU-UNKNOWN', 'LOC-1'));
    }

    public function testFindRecallEntriesSortsNewestFirst(): void
    {
        $this->repo->appendAll([
            new LedgerEntry(
                'e-old',
                'SKU-1',
                20,
                ReasonCode::PurchaseReceipt,
                'actor-1',
                'po-1',
                new DateTimeImmutable('2026-04-01T10:00:00+00:00'),
                ['lotNumber' => 'LOT-42']
            ),
            new LedgerEntry(
                'e-other',
                'SKU-1',
                10,
                ReasonCode::PurchaseReceipt,
                'actor-1',
                'po-2',
                new DateTimeImmutable('2026-04-02T10:00:00+00:00'),
                ['lotNumber' => 'LOT-99']
            ),
            new LedgerEntry(
                'e-new',
                'SKU-1',
                -5,
                ReasonCode::Dispatch,
                'actor-1',
                'so-1',
                new DateTimeImmutable('2026-04-05T10:00:00+00:00'),
                ['lotNumber' => 'LOT-42']
            ),
        ]);

        $recall = $this->repo->findRecallEntries('LOT-42');
        $this->assertCount(2, $recall);
        $this->assertSame('e-new', $recall[0]->id);
        $this->assertSame('e-old', $recall[1]->id);

        $this->assertSame([], $this->repo->findRecallEntries('LOT-NONE'));
    }
}
