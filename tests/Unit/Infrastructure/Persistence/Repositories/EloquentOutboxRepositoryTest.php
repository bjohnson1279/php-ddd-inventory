<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Persistence\Repositories;

use DateTimeImmutable;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use InventoryApp\Domain\Inventory\Events\StockReceived;
use InventoryApp\Domain\Inventory\ValueObjects\LocationId;
use InventoryApp\Domain\Inventory\ValueObjects\Quantity;
use InventoryApp\Domain\Inventory\ValueObjects\SKU;
use InventoryApp\Infrastructure\Models\OutboxEventModel;
use InventoryApp\Infrastructure\Persistence\Repositories\EloquentOutboxRepository;
use PHPUnit\Framework\TestCase;

class EloquentOutboxRepositoryTest extends TestCase
{
    private EloquentOutboxRepository $repo;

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

        Capsule::schema()->create('outbox_events', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('event_name');
            $table->text('payload');
            $table->string('occurred_on');
            $table->string('processed_at')->nullable();
            $table->integer('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->string('next_attempt_at')->nullable();
        });

        $this->repo = new EloquentOutboxRepository();
    }

    public function testSaveArrayAndDomainEventAndFetchPending(): void
    {
        $now = new DateTimeImmutable();
        $this->repo->save([
            'eventName' => 'CustomArrayEvent',
            'occurredOn' => $now,
            'timestamp' => $now,
            'sku' => 'SKU-ARR',
        ]);

        $domainEvent = new StockReceived(
            new SKU('SKU-DOM'),
            new LocationId('LOC-1'),
            10,
            'PO-100',
            $now
        );
        $this->repo->save($domainEvent);

        $pending = $this->repo->fetchPending(10);
        $this->assertCount(2, $pending);
        $eventNames = array_map(fn($e) => $e->eventName, $pending);
        $this->assertContains('CustomArrayEvent', $eventNames);
        $this->assertContains('StockReceived', $eventNames);
    }

    public function testLifecycleMarkProcessedMarkFailedDeadLetterRetryAndStats(): void
    {
        $this->repo->save(['eventName' => 'EvtProcessed', 'val' => 1]);
        $this->repo->save(['eventName' => 'EvtRetryable', 'val' => 2]);
        $this->repo->save(['eventName' => 'EvtDead', 'val' => 3]);

        $models = OutboxEventModel::orderBy('event_name')->get()->keyBy('event_name');

        // Mark one processed
        $this->repo->markProcessed($models['EvtProcessed']->id);

        // Fail one once (still pending/recentFailure)
        $this->repo->markFailed($models['EvtRetryable']->id, 'Transient timeout');

        // Missing ID should be a safe no-op
        $this->repo->markFailed('non-existent-id', 'ignored');

        // Fail one 5 times -> dead-lettered
        for ($i = 0; $i < 5; $i++) {
            $this->repo->markFailed($models['EvtDead']->id, 'Permanent failure #' . ($i + 1));
        }

        $dead = $this->repo->fetchDeadLettered(10, 5);
        $this->assertCount(1, $dead);
        $this->assertSame('EvtDead', $dead[0]->eventName);
        $this->assertSame(5, $dead[0]->attempts);
        $this->assertSame('Permanent failure #5', $dead[0]->lastError);

        $stats = $this->repo->fetchStats(5);
        $this->assertSame(1, $stats['totalPending']);
        $this->assertSame(1, $stats['totalProcessed']);
        $this->assertSame(1, $stats['totalDeadLettered']);
        $this->assertCount(1, $stats['recentFailures']);
        $this->assertSame('EvtRetryable', $stats['recentFailures'][0]->eventName);

        // Retry dead-lettered event resets attempts and makes it pending again
        $this->repo->retryEvent($models['EvtDead']->id);
        $this->assertCount(0, $this->repo->fetchDeadLettered(10, 5));
        $statsAfter = $this->repo->fetchStats(5);
        $this->assertSame(2, $statsAfter['totalPending']);
        $this->assertSame(0, $statsAfter['totalDeadLettered']);
    }
}
