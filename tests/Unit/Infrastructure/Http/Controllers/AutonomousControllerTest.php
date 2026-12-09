<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Http\Controllers;

use Illuminate\Database\Capsule\Manager as Capsule;
use InventoryApp\Infrastructure\Http\Controllers\AutonomousController;
use InventoryApp\Infrastructure\Http\RequestInterface;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Support\UsesInMemorySqlite;

class AutonomousControllerTest extends TestCase
{
    use UsesInMemorySqlite;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemorySqlite();
        Capsule::schema()->create('autonomous_execution_logs', function ($table) {
            $table->string('id')->primary();
            $table->string('tenant_id');
            $table->string('sku');
            $table->string('action');
            $table->integer('quantity');
            $table->string('mode')->default('HUMAN_IN_THE_LOOP');
            $table->string('status')->default('PENDING_APPROVAL');
            $table->string('trigger_source')->default('MANUAL');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('decided_at')->nullable();
        });
    }

    private function mockRequest(array $body = [], array $query = []): RequestInterface
    {
        $req = $this->createMock(RequestInterface::class);
        $req->method('validate')->willReturn($body);
        $req->method('query')->willReturnCallback(static fn(string $key, $default = null) => $query[$key] ?? $default);
        return $req;
    }

    public function testRunListApproveRejectAndIsolation(): void
    {
        $controller = new AutonomousController();

        // Invalid mode -> 400
        $badMode = $controller->run(
            $this->mockRequest(['mode' => 'BOGUS', 'items' => []]),
            'tenant-alpha'
        );
        $this->assertSame(400, $badMode->getStatusCode());

        // Run HUMAN_IN_THE_LOOP
        $run = $controller->run(
            $this->mockRequest([
                'mode' => 'HUMAN_IN_THE_LOOP',
                'items' => [
                    ['sku' => 'SKU-LOW', 'stock' => 2, 'minStock' => 10],
                    ['sku' => 'SKU-OK', 'stock' => 30, 'minStock' => 10],
                ],
            ]),
            'tenant-alpha'
        );
        $this->assertSame(200, $run->getStatusCode());
        $runBody = json_decode($run->getContent(), true);
        $this->assertSame(1, $runBody['runCount']);
        $pendingId = $runBody['logs'][0]['id'];
        $this->assertSame('PENDING_APPROVAL', $runBody['logs'][0]['status']);

        // Run FULLY_AUTONOMOUS
        $auto = $controller->run(
            $this->mockRequest([
                'mode' => 'FULLY_AUTONOMOUS',
                'items' => [['sku' => 'SKU-AUTO', 'stock' => 1, 'minStock' => 5]],
            ]),
            'tenant-alpha'
        );
        $this->assertSame(200, $auto->getStatusCode());
        $this->assertSame('EXECUTED', json_decode($auto->getContent(), true)['logs'][0]['status']);

        // List all, filter, invalid filter -> 400
        $all = $controller->listLogs($this->mockRequest(), 'tenant-alpha');
        $this->assertCount(2, json_decode($all->getContent(), true)['logs']);

        $pending = $controller->listLogs($this->mockRequest([], ['status' => 'PENDING_APPROVAL']), 'tenant-alpha');
        $this->assertCount(1, json_decode($pending->getContent(), true)['logs']);

        $badStatus = $controller->listLogs($this->mockRequest([], ['status' => 'BOGUS']), 'tenant-alpha');
        $this->assertSame(400, $badStatus->getStatusCode());

        // Approve pending -> 200, second approve -> 409, cross-tenant -> 404
        $approved = $controller->approve($this->mockRequest(), 'tenant-alpha', $pendingId);
        $this->assertSame(200, $approved->getStatusCode());
        $this->assertSame('EXECUTED', json_decode($approved->getContent(), true)['status']);
        $this->assertSame(409, $controller->approve($this->mockRequest(), 'tenant-alpha', $pendingId)->getStatusCode());
        $this->assertSame(404, $controller->approve($this->mockRequest(), 'tenant-beta', $pendingId)->getStatusCode());

        // Reject new pending log -> 200, second reject -> 409, missing -> 404
        $run2 = $controller->run(
            $this->mockRequest([
                'mode' => 'HUMAN_IN_THE_LOOP',
                'items' => [['sku' => 'SKU-REJ', 'stock' => 0, 'minStock' => 4]],
            ]),
            'tenant-alpha'
        );
        $rejId = json_decode($run2->getContent(), true)['logs'][0]['id'];
        $rejected = $controller->reject($this->mockRequest(), 'tenant-alpha', $rejId);
        $this->assertSame(200, $rejected->getStatusCode());
        $this->assertSame('REJECTED', json_decode($rejected->getContent(), true)['status']);
        $this->assertSame(409, $controller->reject($this->mockRequest(), 'tenant-alpha', $rejId)->getStatusCode());
        $this->assertSame(404, $controller->reject($this->mockRequest(), 'tenant-alpha', 'missing')->getStatusCode());
    }
}
