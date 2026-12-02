<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Persistence\Repositories;

use DateTimeImmutable;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use InventoryApp\Domain\Inventory\Entities\LedgerEntry;
use InventoryApp\Domain\Inventory\Enums\ReasonCode;
use InventoryApp\Infrastructure\Persistence\Repositories\EloquentLedgerRepository;
use PHPUnit\Framework\TestCase;

class EloquentLedgerRepositoryTest extends TestCase
{
    private EloquentLedgerRepository $repo;

    protected function setUp(): void
    {
        $capsule = new Capsule();
        $capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        $schema = Capsule::schema();
        $schema->create('ledger_entries', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('tenant_id');
            $table->string('variant_id');
            $table->integer('quantity');
            $table->string('reason');
            $table->string('actor_id');
            $table->string('reference_id')->nullable();
            $table->string('occurred_at');
            $table->text('metadata')->nullable();
            $table->string('created_at')->nullable();
        });
        $schema->create('compliance_ledgers', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('tenant_id');
            $table->integer('sequence_number');
            $table->string('actor_id');
            $table->string('event_type');
            $table->text('payload');
            $table->string('previous_hash');
            $table->string('current_hash');
            $table->string('signature');
            $table->string('created_at')->nullable();
        });
        $schema->create('notifications', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('tenant_id');
            $table->string('title');
            $table->text('message');
            $table->string('type');
            $table->boolean('is_read')->default(false);
            $table->string('created_at')->nullable();
        });

        $this->repo = new EloquentLedgerRepository('tenant-1');
    }

    public function testAppendAllEmptyIsNoOp(): void
    {
        $this->repo->appendAll([]);
        $this->assertSame(0, $this->repo->currentQuantity('SKU-1'));
        $this->assertSame([], $this->repo->currentQuantities([]));
        $this->assertSame([], $this->repo->entriesForSkusAndLocation([], 'LOC-1'));
    }

    public function testAppendAndQueryQuantitiesAndEntriesScopedByTenant(): void
    {
        $this->repo->append(new LedgerEntry(
            'le-1',
            'SKU-1',
            20,
            ReasonCode::PurchaseReceipt,
            'actor-1',
            'po-1',
            new DateTimeImmutable('2026-05-01 10:00:00'),
            ['locationId' => 'LOC-A', 'lotNumber' => 'LOT-1']
        ));
        $this->repo->appendAll([
            new LedgerEntry(
                'le-2',
                'SKU-1',
                -6,
                ReasonCode::Sale,
                'actor-1',
                'so-1',
                new DateTimeImmutable('2026-05-02 10:00:00'),
                ['locationId' => 'LOC-B', 'lotNumber' => 'LOT-1']
            ),
            new LedgerEntry(
                'le-3',
                'SKU-2',
                9,
                ReasonCode::OpeningBalance,
                'actor-2',
                null,
                new DateTimeImmutable('2026-05-03 10:00:00'),
                ['locationId' => 'LOC-A']
            ),
        ]);

        // Another tenant's entry must not leak
        $otherRepo = new EloquentLedgerRepository('tenant-2');
        $otherRepo->append(new LedgerEntry(
            'le-other',
            'SKU-1',
            100,
            ReasonCode::PurchaseReceipt,
            'actor-other',
            null,
            new DateTimeImmutable('2026-05-04 10:00:00'),
            ['locationId' => 'LOC-A', 'lotNumber' => 'LOT-1']
        ));

        $this->assertSame(14, $this->repo->currentQuantity('SKU-1'));
        $this->assertSame(
            ['SKU-1' => 14, 'SKU-2' => 9, 'SKU-NONE' => 0],
            $this->repo->currentQuantities(['SKU-1', 'SKU-2', 'SKU-NONE'])
        );

        $allForSku1 = $this->repo->entriesFor('SKU-1');
        $this->assertCount(2, $allForSku1);
        $this->assertSame('le-1', $allForSku1[0]->id);
        $this->assertSame('le-2', $allForSku1[1]->id);

        $locAForSku1 = $this->repo->entriesFor('SKU-1', 'LOC-A');
        $this->assertCount(1, $locAForSku1);
        $this->assertSame('le-1', $locAForSku1[0]->id);

        $bulk = $this->repo->entriesForSkusAndLocation(['SKU-1', 'SKU-2'], 'LOC-A');
        $this->assertCount(2, $bulk);
        $this->assertSame(['le-1', 'le-3'], array_map(fn($e) => $e->id, $bulk));

        $this->assertTrue($this->repo->hasAnyEntries('SKU-1', 'LOC-A'));
        $this->assertFalse($this->repo->hasAnyEntries('SKU-1', 'LOC-Z'));

        $recall = $this->repo->findRecallEntries('LOT-1');
        $this->assertCount(2, $recall);
        $this->assertSame('le-2', $recall[0]->id);
        $this->assertSame('le-1', $recall[1]->id);
    }
}
