<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Http\Controllers;

use Illuminate\Database\Capsule\Manager as Capsule;
use InventoryApp\Application\Notification\Services\NotificationService;
use InventoryApp\Infrastructure\Http\Controllers\NotificationController;
use InventoryApp\Infrastructure\Http\RequestInterface;
use InventoryApp\Infrastructure\Models\NotificationModel;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Support\UsesInMemorySqlite;

class NotificationControllerTest extends TestCase
{
    use UsesInMemorySqlite;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemorySqlite();
        Capsule::schema()->create('notifications', function ($table) {
            $table->string('id')->primary();
            $table->string('tenant_id');
            $table->string('title');
            $table->text('message');
            $table->string('type');
            $table->boolean('is_read')->default(false);
            $table->timestamp('snoozed_until')->nullable();
            $table->timestamp('escalated_at')->nullable();
            $table->integer('escalation_level')->default(0);
            $table->timestamp('created_at')->nullable();
        });
    }

    private function mockRequest(array $body = []): RequestInterface
    {
        $req = $this->createMock(RequestInterface::class);
        $req->method('validate')->willReturn($body);
        return $req;
    }

    public function testListReadReadAllSnoozeAndEscalateLifecycle(): void
    {
        $service = new NotificationService();
        $service->createNotification('tenant-alpha', 'Low Stock', 'SKU-1 below ROP', 'warning');
        $created = NotificationModel::where('tenant_id', 'tenant-alpha')->first();
        $this->assertNotNull($created);

        $controller = new NotificationController();

        // List
        $listRes = $controller->list($this->mockRequest(), 'tenant-alpha');
        $this->assertSame(200, $listRes->getStatusCode());
        $listBody = json_decode($listRes->getContent(), true);
        $this->assertCount(1, $listBody['notifications']);

        // Snooze with explicit timestamp
        $snoozeRes = $controller->snooze(
            $this->mockRequest(['snoozedUntil' => '2026-12-31 12:00:00']),
            'tenant-alpha',
            $created->id
        );
        $this->assertSame(200, $snoozeRes->getStatusCode());
        $snoozeBody = json_decode($snoozeRes->getContent(), true);
        $this->assertSame('2026-12-31 12:00:00', $snoozeBody['notification']['snoozed_until']);

        // Snooze invalid duration -> 400
        $badSnooze = $controller->snooze(
            $this->mockRequest(['durationMinutes' => 0]),
            'tenant-alpha',
            $created->id
        );
        $this->assertSame(400, $badSnooze->getStatusCode());

        // Cross-tenant snooze -> 404
        $crossSnooze = $controller->snooze(
            $this->mockRequest(['durationMinutes' => 30]),
            'tenant-beta',
            $created->id
        );
        $this->assertSame(404, $crossSnooze->getStatusCode());

        // Escalate with reason
        $escRes = $controller->escalate(
            $this->mockRequest(['reason' => 'SLA breached']),
            'tenant-alpha',
            $created->id
        );
        $this->assertSame(200, $escRes->getStatusCode());
        $escBody = json_decode($escRes->getContent(), true);
        $this->assertSame(1, $escBody['notification']['escalation_level']);
        $this->assertSame('error', $escBody['notification']['type']);
        $this->assertNotNull($escBody['notification']['escalated_at']);
        $this->assertStringContainsString('SLA breached', $escBody['notification']['message']);

        // Cross-tenant escalate -> 404
        $crossEsc = $controller->escalate($this->mockRequest(), 'tenant-beta', $created->id);
        $this->assertSame(404, $crossEsc->getStatusCode());

        // Read & ReadAll
        $readRes = $controller->read($this->mockRequest(), 'tenant-alpha', $created->id);
        $this->assertSame(200, $readRes->getStatusCode());
        $readAllRes = $controller->readAll($this->mockRequest(), 'tenant-alpha');
        $this->assertSame(200, $readAllRes->getStatusCode());
    }
}
