<?php

declare(strict_types=1);

namespace InventoryApp\Infrastructure\Canonical;

use InvalidArgumentException;
use PDO;
use Ramsey\Uuid\Uuid;
use RuntimeException;

class JournalBalanceException extends InvalidArgumentException {}
class JournalNotFoundException extends RuntimeException {}

class CanonicalJournalsOutboxRepository
{
    private const RESERVED_SCHEMAS = ['public', 'pg_catalog', 'information_schema'];

    private PDO $pdo;
    private string $schema;

    public function __construct(PDO $pdo, string $schema = 'inventory')
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $schema) || in_array($schema, self::RESERVED_SCHEMAS, true)) {
            throw new InvalidArgumentException("Invalid canonical schema name: {$schema}");
        }
        $this->pdo = $pdo;
        $this->schema = $schema;
    }

    public function getSchema(): string
    {
        return $this->schema;
    }

    private function tbl(string $name): string
    {
        return "\"{$this->schema}\".\"{$name}\"";
    }

    private function withTenantTx(string $tenantId, callable $fn)
    {
        if (trim($tenantId) === '') {
            throw new InvalidArgumentException('tenantId is required for canonical RLS context');
        }
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->prepare("SELECT set_config('inventory.tenant_id', :tenant_id, true)");
            $stmt->execute([':tenant_id' => $tenantId]);
            $result = $fn($this->pdo);
            $this->pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function validateLines(array $lines): void
    {
        if (count($lines) < 2 || count($lines) > 100) {
            throw new JournalBalanceException('Posted journal must have between 2 and 100 lines');
        }
        $debits = 0;
        $credits = 0;
        foreach ($lines as $ln) {
            $amt = (int)($ln['amountCents'] ?? $ln['amount_cents'] ?? 0);
            if ($amt < 1) {
                throw new JournalBalanceException('Line amountCents must be >= 1');
            }
            $side = strtoupper((string)($ln['side'] ?? ''));
            if ($side === 'DEBIT') {
                $debits += $amt;
            } elseif ($side === 'CREDIT') {
                $credits += $amt;
            } else {
                throw new JournalBalanceException("Invalid journal line side: {$side}");
            }
        }
        if ($debits === 0 || $debits !== $credits) {
            throw new JournalBalanceException("Unbalanced journal: debits={$debits}, credits={$credits}");
        }
    }

    public function postJournal(
        string $tenantId,
        string $journalId,
        string $entryDate,
        string $description,
        string $accountingMethod,
        string $currency,
        string $actorId,
        string $kind,
        array $lines,
        ?string $sourceId = null,
        ?string $referenceId = null,
        ?string $reversalOf = null
    ): array {
        $this->validateLines($lines);

        return $this->withTenantTx($tenantId, function (PDO $pdo) use (
            $tenantId, $journalId, $entryDate, $description, $accountingMethod, $currency, $actorId, $kind, $lines, $sourceId, $referenceId, $reversalOf
        ) {
            if ($sourceId !== null && $sourceId !== '') {
                $ex = $pdo->prepare("SELECT id FROM {$this->tbl('journals')} WHERE tenant_id = :tenant_id AND source_id = :source_id");
                $ex->execute([':tenant_id' => $tenantId, ':source_id' => $sourceId]);
                $row = $ex->fetch(PDO::FETCH_ASSOC);
                if ($row) {
                    return $this->loadJournalInTx($pdo, $tenantId, (string)$row['id']);
                }
            }

            $lock = $pdo->prepare('SELECT pg_advisory_xact_lock(hashtext(:lock_key))');
            $lock->execute([':lock_key' => "{$this->schema}:{$tenantId}:journals"]);

            $numStmt = $pdo->prepare("SELECT COALESCE(MAX(number), 0) + 1 AS next_num FROM {$this->tbl('journals')} WHERE tenant_id = :tenant_id");
            $numStmt->execute([':tenant_id' => $tenantId]);
            $numRow = $numStmt->fetch(PDO::FETCH_ASSOC);
            $nextNum = (int)($numRow['next_num'] ?? 1);

            $pdo->prepare(
                "INSERT INTO {$this->tbl('journals')}
                 (tenant_id, id, number, entry_date, description, accounting_method, currency,
                  status, source_id, reversal_of, reference_id, actor_id, kind)
                 VALUES (:tenant_id, :id, :number, CAST(:entry_date AS date), :description, :accounting_method, :currency,
                         'DRAFT', :source_id, :reversal_of, :reference_id, :actor_id, :kind)"
            )->execute([
                ':tenant_id' => $tenantId,
                ':id' => $journalId,
                ':number' => $nextNum,
                ':entry_date' => $entryDate,
                ':description' => $description,
                ':accounting_method' => strtoupper($accountingMethod),
                ':currency' => strtoupper($currency),
                ':source_id' => $sourceId,
                ':reversal_of' => $reversalOf,
                ':reference_id' => $referenceId,
                ':actor_id' => $actorId,
                ':kind' => strtoupper($kind),
            ]);

            $lineStmt = $pdo->prepare(
                "INSERT INTO {$this->tbl('journal_lines')}
                 (tenant_id, id, journal_id, account_code, account_name, account_category, side, amount_cents, memo)
                 VALUES (:tenant_id, :id, :journal_id, :account_code, :account_name, :account_category, :side, :amount_cents, :memo)"
            );
            foreach ($lines as $ln) {
                $lineStmt->execute([
                    ':tenant_id' => $tenantId,
                    ':id' => $ln['id'] ?? Uuid::uuid4()->toString(),
                    ':journal_id' => $journalId,
                    ':account_code' => $ln['accountCode'] ?? $ln['account_code'],
                    ':account_name' => $ln['accountName'] ?? $ln['account_name'],
                    ':account_category' => $ln['accountCategory'] ?? $ln['account_category'],
                    ':side' => strtoupper((string)$ln['side']),
                    ':amount_cents' => (int)($ln['amountCents'] ?? $ln['amount_cents']),
                    ':memo' => $ln['memo'] ?? null,
                ]);
            }

            $pdo->prepare("UPDATE {$this->tbl('journals')} SET status = 'POSTED' WHERE tenant_id = :tenant_id AND id = :id")
                ->execute([':tenant_id' => $tenantId, ':id' => $journalId]);

            return $this->loadJournalInTx($pdo, $tenantId, $journalId);
        });
    }

    public function reverseJournal(
        string $tenantId,
        string $originalJournalId,
        string $reversalId,
        string $entryDate,
        string $actorId,
        ?string $description = null
    ): array {
        $original = $this->getJournal($tenantId, $originalJournalId);
        if ($original === null) {
            throw new JournalNotFoundException("Journal {$originalJournalId} not found for tenant {$tenantId}");
        }
        $flipped = array_map(static fn (array $ln) => [
            'accountCode' => $ln['accountCode'],
            'accountName' => $ln['accountName'],
            'accountCategory' => $ln['accountCategory'],
            'side' => $ln['side'] === 'DEBIT' ? 'CREDIT' : 'DEBIT',
            'amountCents' => $ln['amountCents'],
            'memo' => $ln['memo'],
        ], $original['lines']);

        return $this->postJournal(
            $tenantId,
            $reversalId,
            $entryDate,
            $description ?? ("Reversal of journal #{$original['number']}"),
            $original['accountingMethod'],
            $original['currency'],
            $actorId,
            'REVERSAL',
            $flipped,
            null,
            $original['referenceId'],
            $original['id']
        );
    }

    public function getJournal(string $tenantId, string $journalId): ?array
    {
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $journalId) {
            $stmt = $pdo->prepare(
                "SELECT tenant_id, id, number, entry_date, description, accounting_method, currency,
                        status, source_id, reversal_of, reference_id, actor_id, kind
                 FROM {$this->tbl('journals')} WHERE tenant_id = :tenant_id AND id = :id"
            );
            $stmt->execute([':tenant_id' => $tenantId, ':id' => $journalId]);
            $hdr = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$hdr) {
                return null;
            }
            return $this->loadJournalInTx($pdo, $tenantId, $journalId, $hdr);
        });
    }

    public function appendOutboxEvent(
        string $tenantId,
        string $streamId,
        string $aggregateType,
        string $aggregateId,
        string $eventType,
        array $payload,
        ?string $eventId = null
    ): array {
        if (array_is_list($payload) && count($payload) > 0) {
            throw new InvalidArgumentException('Outbox event payload must be an associative JSON object');
        }
        $id = $eventId ?? Uuid::uuid4()->toString();
        $payloadJson = count($payload) === 0 ? '{}' : json_encode($payload);

        return $this->withTenantTx($tenantId, function (PDO $pdo) use (
            $tenantId, $streamId, $aggregateType, $aggregateId, $eventType, $payload, $payloadJson, $id
        ) {
            $pdo->prepare(
                "INSERT INTO {$this->tbl('outbox_streams')} (tenant_id, id, next_sequence)
                 VALUES (:tenant_id, :stream_id, 1) ON CONFLICT (tenant_id, id) DO NOTHING"
            )->execute([':tenant_id' => $tenantId, ':stream_id' => $streamId]);

            $seqStmt = $pdo->prepare(
                "SELECT next_sequence FROM {$this->tbl('outbox_streams')}
                 WHERE tenant_id = :tenant_id AND id = :stream_id FOR UPDATE"
            );
            $seqStmt->execute([':tenant_id' => $tenantId, ':stream_id' => $streamId]);
            $seqRow = $seqStmt->fetch(PDO::FETCH_ASSOC);
            $sequence = (int)$seqRow['next_sequence'];

            $pdo->prepare(
                "UPDATE {$this->tbl('outbox_streams')} SET next_sequence = next_sequence + 1
                 WHERE tenant_id = :tenant_id AND id = :stream_id"
            )->execute([':tenant_id' => $tenantId, ':stream_id' => $streamId]);

            $pdo->prepare(
                "INSERT INTO {$this->tbl('outbox_events')}
                 (tenant_id, id, stream_id, sequence, aggregate_type, aggregate_id, event_type, payload, status)
                 VALUES (:tenant_id, :id, :stream_id, :sequence, :aggregate_type, :aggregate_id, :event_type, CAST(:payload AS jsonb), 'PENDING')"
            )->execute([
                ':tenant_id' => $tenantId,
                ':id' => $id,
                ':stream_id' => $streamId,
                ':sequence' => $sequence,
                ':aggregate_type' => $aggregateType,
                ':aggregate_id' => $aggregateId,
                ':event_type' => $eventType,
                ':payload' => $payloadJson,
            ]);

            return [
                'tenantId' => $tenantId,
                'id' => $id,
                'streamId' => $streamId,
                'sequence' => $sequence,
                'aggregateType' => $aggregateType,
                'aggregateId' => $aggregateId,
                'eventType' => $eventType,
                'payload' => $payload,
                'status' => 'PENDING',
                'attempts' => 0,
                'cycleAttempts' => 0,
                'version' => 0,
                'leaseToken' => null,
            ];
        });
    }

    public function leaseNextOutboxEvent(string $tenantId, string $leaseToken, int $leaseSeconds = 30): ?array
    {
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $leaseToken, $leaseSeconds) {
            $sel = $pdo->prepare(
                "SELECT id, version FROM {$this->tbl('outbox_events')}
                 WHERE tenant_id = :tenant_id AND status IN ('PENDING', 'RETRY')
                   AND (next_attempt_at IS NULL OR next_attempt_at <= now())
                 ORDER BY occurred_at ASC, sequence ASC
                 FOR UPDATE SKIP LOCKED LIMIT 1"
            );
            $sel->execute([':tenant_id' => $tenantId]);
            $row = $sel->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return null;
            }

            $upd = $pdo->prepare(
                "UPDATE {$this->tbl('outbox_events')}
                 SET status = 'INFLIGHT', lease_token = :lease_token,
                     lease_expires_at = now() + (:lease_seconds * interval '1 second'),
                     last_attempt_at = now(), attempts = attempts + 1,
                     cycle_attempts = cycle_attempts + 1, version = version + 1
                 WHERE tenant_id = :tenant_id AND id = :id AND version = :version
                 RETURNING tenant_id, id, stream_id, sequence, aggregate_type, aggregate_id,
                           event_type, payload, status, attempts, cycle_attempts, version, lease_token"
            );
            $upd->execute([
                ':lease_token' => $leaseToken,
                ':lease_seconds' => $leaseSeconds,
                ':tenant_id' => $tenantId,
                ':id' => $row['id'],
                ':version' => (int)$row['version'],
            ]);
            $leased = $upd->fetch(PDO::FETCH_ASSOC);
            $payload = is_string($leased['payload']) ? json_decode($leased['payload'], true) : $leased['payload'];
            return [
                'tenantId' => (string)$leased['tenant_id'],
                'id' => (string)$leased['id'],
                'streamId' => (string)$leased['stream_id'],
                'sequence' => (int)$leased['sequence'],
                'aggregateType' => (string)$leased['aggregate_type'],
                'aggregateId' => (string)$leased['aggregate_id'],
                'eventType' => (string)$leased['event_type'],
                'payload' => $payload,
                'status' => (string)$leased['status'],
                'attempts' => (int)$leased['attempts'],
                'cycleAttempts' => (int)$leased['cycle_attempts'],
                'version' => (int)$leased['version'],
                'leaseToken' => $leased['lease_token'],
            ];
        });
    }

    public function markOutboxPublished(string $tenantId, string $eventId, string $leaseToken): bool
    {
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $eventId, $leaseToken) {
            $stmt = $pdo->prepare(
                "UPDATE {$this->tbl('outbox_events')}
                 SET status = 'PUBLISHED', lease_token = NULL, lease_expires_at = NULL,
                     published_at = now(), version = version + 1
                 WHERE tenant_id = :tenant_id AND id = :id AND status = 'INFLIGHT' AND lease_token = :lease_token
                 RETURNING id"
            );
            $stmt->execute([':tenant_id' => $tenantId, ':id' => $eventId, ':lease_token' => $leaseToken]);
            return $stmt->fetch(PDO::FETCH_ASSOC) !== false;
        });
    }

    private function loadJournalInTx(PDO $pdo, string $tenantId, string $journalId, ?array $hdr = null): array
    {
        if ($hdr === null) {
            $stmt = $pdo->prepare(
                "SELECT tenant_id, id, number, entry_date, description, accounting_method, currency,
                        status, source_id, reversal_of, reference_id, actor_id, kind
                 FROM {$this->tbl('journals')} WHERE tenant_id = :tenant_id AND id = :id"
            );
            $stmt->execute([':tenant_id' => $tenantId, ':id' => $journalId]);
            $hdr = $stmt->fetch(PDO::FETCH_ASSOC);
        }

        $lStmt = $pdo->prepare(
            "SELECT id, account_code, account_name, account_category, side, amount_cents, memo
             FROM {$this->tbl('journal_lines')}
             WHERE tenant_id = :tenant_id AND journal_id = :journal_id ORDER BY id ASC"
        );
        $lStmt->execute([':tenant_id' => $tenantId, ':journal_id' => $journalId]);
        $rawLines = $lStmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'tenantId' => (string)$hdr['tenant_id'],
            'id' => (string)$hdr['id'],
            'number' => (int)$hdr['number'],
            'entryDate' => (string)$hdr['entry_date'],
            'description' => (string)$hdr['description'],
            'accountingMethod' => (string)$hdr['accounting_method'],
            'currency' => (string)$hdr['currency'],
            'status' => (string)$hdr['status'],
            'kind' => (string)$hdr['kind'],
            'actorId' => (string)$hdr['actor_id'],
            'sourceId' => $hdr['source_id'] ?? null,
            'reversalOf' => $hdr['reversal_of'] ?? null,
            'referenceId' => $hdr['reference_id'] ?? null,
            'lines' => array_map(static fn (array $l) => [
                'id' => (string)$l['id'],
                'accountCode' => (string)$l['account_code'],
                'accountName' => (string)$l['account_name'],
                'accountCategory' => (string)$l['account_category'],
                'side' => (string)$l['side'],
                'amountCents' => (int)$l['amount_cents'],
                'memo' => $l['memo'] ?? null,
            ], $rawLines),
        ];
    }
}
