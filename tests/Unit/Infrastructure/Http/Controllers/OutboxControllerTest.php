<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Http\Controllers;

use DateTimeImmutable;
use DomainException;
use InventoryApp\Domain\Shared\Repositories\OutboxRepositoryInterface;
use InventoryApp\Infrastructure\Http\Controllers\OutboxController;
use InventoryApp\Infrastructure\Http\RequestInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class OutboxControllerTest extends TestCase
{
    private function makeEvent(): object
    {
        $e = new \stdClass();
        $e->id = 'evt-1';
        $e->eventName = 'StockReceived';
        $e->payload = json_encode(['sku' => 'SKU-1']);
        $e->occurredOn = new DateTimeImmutable('2026-12-01T10:00:00+00:00');
        $e->processedAt = null;
        $e->attempts = 5;
        $e->lastError = 'Connection refused';
        $e->nextAttemptAt = new DateTimeImmutable('2026-12-01T11:00:00+00:00');
        return $e;
    }

    public function testListDeadLetteredSuccessAndErrors(): void
    {
        $controller = new OutboxController();

        $req = $this->createMock(RequestInterface::class);
        $req->method('query')->willReturnMap([
            ['limit', null, '25'],
            ['maxAttempts', null, '3'],
        ]);

        $repo = $this->createMock(OutboxRepositoryInterface::class);
        $repo->expects($this->once())->method('fetchDeadLettered')->with(25, 3)->willReturn([$this->makeEvent()]);

        $res = $controller->listDeadLettered($req, $repo);
        $this->assertSame(200, $res->getStatusCode());
        $data = json_decode($res->getContent(), true);
        $this->assertSame('evt-1', $data[0]['id']);

        $repoErr = $this->createMock(OutboxRepositoryInterface::class);
        $repoErr->method('fetchDeadLettered')->willThrowException(new DomainException('Invalid limit'));
        $this->assertSame(400, $controller->listDeadLettered($req, $repoErr)->getStatusCode());

        $repo500 = $this->createMock(OutboxRepositoryInterface::class);
        $repo500->method('fetchDeadLettered')->willThrowException(new RuntimeException('DB down'));
        $this->assertSame(500, $controller->listDeadLettered($req, $repo500)->getStatusCode());
    }

    public function testRetrySuccessAndErrors(): void
    {
        $controller = new OutboxController();
        $req = $this->createMock(RequestInterface::class);

        $repo = $this->createMock(OutboxRepositoryInterface::class);
        $repo->expects($this->once())->method('retryEvent')->with('evt-1');

        $res = $controller->retry($req, 'evt-1', $repo);
        $this->assertSame(200, $res->getStatusCode());

        $repo400 = $this->createMock(OutboxRepositoryInterface::class);
        $repo400->method('retryEvent')->willThrowException(new DomainException('Not found'));
        $this->assertSame(400, $controller->retry($req, 'evt-missing', $repo400)->getStatusCode());

        $repo500 = $this->createMock(OutboxRepositoryInterface::class);
        $repo500->method('retryEvent')->willThrowException(new RuntimeException('Boom'));
        $this->assertSame(500, $controller->retry($req, 'evt-1', $repo500)->getStatusCode());
    }

    public function testGetStatsSuccessAndErrors(): void
    {
        $controller = new OutboxController();
        $req = $this->createMock(RequestInterface::class);
        $req->method('query')->willReturn(null);

        $repo = $this->createMock(OutboxRepositoryInterface::class);
        $repo->expects($this->once())->method('fetchStats')->with(5)->willReturn([
            'totalPending' => 2,
            'totalProcessed' => 10,
            'totalDeadLettered' => 1,
            'recentFailures' => [$this->makeEvent()],
        ]);

        $res = $controller->getStats($req, $repo);
        $this->assertSame(200, $res->getStatusCode());
        $data = json_decode($res->getContent(), true);
        $this->assertSame(10, $data['totalProcessed']);
        $this->assertCount(1, $data['recentFailures']);

        $repo400 = $this->createMock(OutboxRepositoryInterface::class);
        $repo400->method('fetchStats')->willThrowException(new DomainException('Bad param'));
        $this->assertSame(400, $controller->getStats($req, $repo400)->getStatusCode());

        $repo500 = $this->createMock(OutboxRepositoryInterface::class);
        $repo500->method('fetchStats')->willThrowException(new RuntimeException('DB failed'));
        $this->assertSame(500, $controller->getStats($req, $repo500)->getStatusCode());
    }
}
