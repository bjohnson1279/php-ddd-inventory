<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Http\Controllers;

use DomainException;
use InventoryApp\Domain\Accounting\Aggregates\JournalEntry;
use InventoryApp\Domain\Accounting\Repositories\JournalRepositoryInterface;
use InventoryApp\Infrastructure\Http\Controllers\JournalController;
use InventoryApp\Infrastructure\Http\RequestInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class JournalControllerTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_SERVER['auth.tenant_id']);
    }

    public function testRecordBalancedEntryWithAllAccountCodes(): void
    {
        $_SERVER['auth.tenant_id'] = 'tenant-acc';
        $controller = new JournalController();

        $req = $this->createMock(RequestInterface::class);
        $req->method('validate')->willReturn([
            'date' => '2026-12-01',
            'description' => 'Multi-account adjustment',
            'method' => 'accrual',
            'lines' => [
                ['account' => '1000', 'amount' => 100, 'type' => 'debit', 'memo' => 'Cash'],
                ['account' => '1100', 'amount' => 100, 'type' => 'debit'],
                ['account' => '1200', 'amount' => 100, 'type' => 'debit'],
                ['account' => '5000', 'amount' => 100, 'type' => 'debit'],
                ['account' => '5100', 'amount' => 100, 'type' => 'debit'],
                ['account' => '2000', 'amount' => 200, 'type' => 'credit'],
                ['account' => '4000', 'amount' => 200, 'type' => 'credit'],
                ['account' => '9999', 'amount' => 100, 'type' => 'credit'],
            ],
        ]);

        $repo = $this->createMock(JournalRepositoryInterface::class);
        $repo->expects($this->once())->method('save')->with($this->isInstanceOf(JournalEntry::class));

        $res = $controller->record($req, $repo);
        $this->assertSame(201, $res->getStatusCode());
        $data = json_decode($res->getContent(), true);
        $this->assertArrayHasKey('id', $data);
    }

    public function testRecordValidationAndErrorPaths(): void
    {
        $controller = new JournalController();
        $repo = $this->createMock(JournalRepositoryInterface::class);

        $reqBadMethod = $this->createMock(RequestInterface::class);
        $reqBadMethod->method('validate')->willReturn([
            'date' => '2026-12-01',
            'description' => 'Bad method',
            'method' => 'invalid_method',
            'lines' => [],
        ]);
        $this->assertSame(400, $controller->record($reqBadMethod, $repo)->getStatusCode());

        $reqBadType = $this->createMock(RequestInterface::class);
        $reqBadType->method('validate')->willReturn([
            'date' => '2026-12-01',
            'description' => 'Bad type',
            'method' => 'accrual',
            'lines' => [
                ['account' => '1000', 'amount' => 100, 'type' => 'sideways'],
            ],
        ]);
        $this->assertSame(400, $controller->record($reqBadType, $repo)->getStatusCode());

        $reqMissingLine = $this->createMock(RequestInterface::class);
        $reqMissingLine->method('validate')->willReturn([
            'date' => '2026-12-01',
            'description' => 'Incomplete line',
            'method' => 'accrual',
            'lines' => [
                ['account' => '1000'],
            ],
        ]);
        $this->assertSame(500, $controller->record($reqMissingLine, $repo)->getStatusCode());
    }

    public function testListFiltersByTenantAndHandlesErrors(): void
    {
        $_SERVER['auth.tenant_id'] = 'tenant-a';
        $controller = new JournalController();
        $req = $this->createMock(RequestInterface::class);

        $repo = $this->createMock(JournalRepositoryInterface::class);
        $repo->method('all')->willReturn([
            ['id' => 'j-1', 'tenantId' => 'tenant-a'],
            ['id' => 'j-2', 'tenantId' => 'tenant-b'],
        ]);

        $res = $controller->list($req, $repo);
        $this->assertSame(200, $res->getStatusCode());
        $data = json_decode($res->getContent(), true);
        $this->assertCount(1, $data['entries']);
        $this->assertSame('j-1', $data['entries'][0]['id']);

        $repo400 = $this->createMock(JournalRepositoryInterface::class);
        $repo400->method('all')->willThrowException(new DomainException('Bad state'));
        $this->assertSame(400, $controller->list($req, $repo400)->getStatusCode());

        $repo500 = $this->createMock(JournalRepositoryInterface::class);
        $repo500->method('all')->willThrowException(new RuntimeException('DB err'));
        $this->assertSame(500, $controller->list($req, $repo500)->getStatusCode());
    }
}
