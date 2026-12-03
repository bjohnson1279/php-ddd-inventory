<?php

declare(strict_types=1);

namespace Tests\Unit;

use InventoryApp\Infrastructure\Canonical\CanonicalJournalsOutboxRepository;
use InventoryApp\Infrastructure\Canonical\JournalBalanceException;
use InventoryApp\Infrastructure\Canonical\JournalNotFoundException;
use InvalidArgumentException;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

class CanonicalJournalsOutboxRepositoryTest extends TestCase
{
    private function makePdoMock(array $fetchQueue, array $fetchAllQueue = []): PDO
    {
        $inTx = false;
        $fq = $fetchQueue;
        $faq = $fetchAllQueue;

        $pdo = $this->createMock(PDO::class);
        $pdo->method('beginTransaction')->willReturnCallback(function () use (&$inTx) { $inTx = true; return true; });
        $pdo->method('commit')->willReturnCallback(function () use (&$inTx) { $inTx = false; return true; });
        $pdo->method('rollBack')->willReturnCallback(function () use (&$inTx) { $inTx = false; return true; });
        $pdo->method('inTransaction')->willReturnCallback(function () use (&$inTx) { return $inTx; });
        $pdo->method('prepare')->willReturnCallback(function () use (&$fq, &$faq) {
            $stmt = $this->createMock(PDOStatement::class);
            $stmt->method('execute')->willReturn(true);
            $stmt->method('fetch')->willReturnCallback(function () use (&$fq) {
                return count($fq) > 0 ? array_shift($fq) : false;
            });
            $stmt->method('fetchAll')->willReturnCallback(function () use (&$faq) {
                return count($faq) > 0 ? array_shift($faq) : [];
            });
            return $stmt;
        });

        return $pdo;
    }

    public function testSchemaAndBalanceValidation(): void
    {
        $pdo = $this->makePdoMock([]);
        $repo = new CanonicalJournalsOutboxRepository($pdo, 'inventory');
        $this->assertSame('inventory', $repo->getSchema());

        try {
            new CanonicalJournalsOutboxRepository($pdo, 'public');
            $this->fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('Invalid canonical schema name', $e->getMessage());
        }

        try {
            $repo->postJournal('t1', 'j1', '2026-12-03', 'Bad', 'ACCRUAL', 'USD', 'a1', 'MANUAL', [
                ['accountCode' => '1000', 'accountName' => 'Cash', 'accountCategory' => 'ASSET', 'side' => 'DEBIT', 'amountCents' => 100],
            ]);
            $this->fail('Expected JournalBalanceException');
        } catch (JournalBalanceException $e) {
            $this->assertStringContainsString('between 2 and 100', $e->getMessage());
        }

        $this->expectException(JournalBalanceException::class);
        $repo->postJournal('t1', 'j1', '2026-12-03', 'Unbal', 'ACCRUAL', 'USD', 'a1', 'MANUAL', [
            ['accountCode' => '1000', 'accountName' => 'Cash', 'accountCategory' => 'ASSET', 'side' => 'DEBIT', 'amountCents' => 100],
            ['accountCode' => '4000', 'accountName' => 'Rev', 'accountCategory' => 'REVENUE', 'side' => 'CREDIT', 'amountCents' => 50],
        ]);
    }

    public function testPostIdempotentReverseAndOutboxLifecycle(): void
    {
        $hdr = [
            'tenant_id' => 't1', 'id' => 'j1', 'number' => 1, 'entry_date' => '2026-12-03', 'description' => 'Sale',
            'accounting_method' => 'ACCRUAL', 'currency' => 'USD', 'status' => 'POSTED', 'source_id' => 'src-1',
            'reversal_of' => null, 'reference_id' => 'ref-1', 'actor_id' => 'a1', 'kind' => 'MANUAL',
        ];
        $revHdr = array_merge($hdr, ['id' => 'rev-1', 'number' => 2, 'kind' => 'REVERSAL', 'reversal_of' => 'j1', 'source_id' => null]);
        $dbLines = [
            ['id' => 'l1', 'account_code' => '1000', 'account_name' => 'Cash', 'account_category' => 'ASSET', 'side' => 'DEBIT', 'amount_cents' => 500, 'memo' => null],
            ['id' => 'l2', 'account_code' => '4000', 'account_name' => 'Rev', 'account_category' => 'REVENUE', 'side' => 'CREDIT', 'amount_cents' => 500, 'memo' => null],
        ];
        $inputLines = [
            ['accountCode' => '1000', 'accountName' => 'Cash', 'accountCategory' => 'ASSET', 'side' => 'DEBIT', 'amountCents' => 500],
            ['accountCode' => '4000', 'accountName' => 'Rev', 'accountCategory' => 'REVENUE', 'side' => 'CREDIT', 'amountCents' => 500],
        ];
        $leasedRow = [
            'tenant_id' => 't1', 'id' => 'ev-1', 'stream_id' => 'stock-1', 'sequence' => 1,
            'aggregate_type' => 'Stock', 'aggregate_id' => 'v1', 'event_type' => 'StockReceived',
            'payload' => '{"qty":10}', 'status' => 'INFLIGHT', 'attempts' => 1, 'cycle_attempts' => 1, 'version' => 1, 'lease_token' => 'tok-1',
        ];

        $pdo = $this->makePdoMock([
            // postJournal
            false, ['next_num' => 1], $hdr,
            // idempotent replay
            ['id' => 'j1'], $hdr,
            // reverse missing
            false,
            // reverse ok: getJournal + postJournal
            $hdr, ['next_num' => 2], $revHdr,
            // outbox append
            ['next_sequence' => 1],
            // outbox lease empty
            false,
            // outbox lease ok
            ['id' => 'ev-1', 'version' => 0], $leasedRow,
            // mark published ok & stale
            ['id' => 'ev-1'],
            false,
        ], [$dbLines, $dbLines, $dbLines, $dbLines]);

        $repo = new CanonicalJournalsOutboxRepository($pdo);

        $posted = $repo->postJournal('t1', 'j1', '2026-12-03', 'Sale', 'ACCRUAL', 'USD', 'a1', 'MANUAL', $inputLines, 'src-1');
        $this->assertSame('POSTED', $posted['status']);
        $this->assertSame(1, $posted['number']);

        $replay = $repo->postJournal('t1', 'j1-dup', '2026-12-03', 'Sale', 'ACCRUAL', 'USD', 'a1', 'MANUAL', $inputLines, 'src-1');
        $this->assertSame('j1', $replay['id']);

        try {
            $repo->reverseJournal('t1', 'missing', 'r0', '2026-12-03', 'a1');
            $this->fail('Expected JournalNotFoundException');
        } catch (JournalNotFoundException $e) {
            $this->assertStringContainsString('not found', $e->getMessage());
        }

        $rev = $repo->reverseJournal('t1', 'j1', 'rev-1', '2026-12-03', 'a1');
        $this->assertSame('j1', $rev['reversalOf']);

        $ev = $repo->appendOutboxEvent('t1', 'stock-1', 'Stock', 'v1', 'StockReceived', ['qty' => 10], 'ev-1');
        $this->assertSame(1, $ev['sequence']);
        $this->assertNull($repo->leaseNextOutboxEvent('t1', 'tok-0'));
        $leased = $repo->leaseNextOutboxEvent('t1', 'tok-1');
        $this->assertSame('INFLIGHT', $leased['status']);
        $this->assertTrue($repo->markOutboxPublished('t1', 'ev-1', 'tok-1'));
        $this->assertFalse($repo->markOutboxPublished('t1', 'ev-1', 'wrong'));
    }
}
