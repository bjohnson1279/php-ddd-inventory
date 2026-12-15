<?php

declare(strict_types=1);

namespace InventoryApp\Infrastructure\Idempotency;

use InventoryApp\Infrastructure\Canonical\CanonicalCatalogStockRepository;
use InventoryApp\Infrastructure\Canonical\InvalidIdempotencyKeyException;
use PDO;
use PDOException;
use RuntimeException;

/** 409 (same key still running) or 422 (same key, different request). */
final class IdempotencyConflictException extends RuntimeException
{
    public function __construct(public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}

/**
 * Idempotency for the legacy (non-canonical) stock mutations.
 *
 * The legacy use cases write through several repositories without one transaction, so the
 * outcome cannot be recorded atomically with the stock change. The guard claims the key first
 * (a PENDING row in stock_mutation_keys, unique per tenant and key), runs the mutation, then
 * stores the response. A same-key retry replays the stored response; a retry that arrives
 * while the first attempt is still running gets a 409, which a client retries later. A failed
 * attempt releases the key. If the process dies mid-mutation the key stays PENDING and keeps
 * answering 409, so a possibly-applied mutation is never applied twice.
 *
 * The key is optional on legacy routes: without one the route behaves exactly as before.
 */
final class LegacyStockMutationGuard
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * The key from the Idempotency-Key header or body mutationId; null when neither is sent.
     *
     * @throws InvalidIdempotencyKeyException when they disagree or the key is malformed
     */
    public static function keyFrom(mixed $header, array $body): ?string
    {
        $fromBody = $body['mutationId'] ?? null;
        if ($header === null && $fromBody === null) {
            return null;
        }
        $headerKey = $header === null ? null : CanonicalCatalogStockRepository::normalizeIdempotencyKey($header);
        $bodyKey = $fromBody === null ? null : CanonicalCatalogStockRepository::normalizeIdempotencyKey($fromBody);
        if ($headerKey !== null && $bodyKey !== null && $headerKey !== $bodyKey) {
            throw new InvalidIdempotencyKeyException('Idempotency-Key header and mutationId differ');
        }
        return $headerKey ?? $bodyKey;
    }

    /** Stable sha256 of the request fields that define "the same mutation". */
    public static function fingerprint(array $fields): string
    {
        ksort($fields);
        return hash('sha256', json_encode($fields, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
    }

    /**
     * Runs $mutate at most once per tenant and key.
     *
     * @param callable(): array{status:int, content:string} $mutate
     * @return array{status:int, content:string, replayed:bool}
     */
    public function run(string $tenantId, string $key, string $fingerprint, callable $mutate): array
    {
        try {
            $this->pdo->prepare(
                "INSERT INTO stock_mutation_keys (tenant_id, mutation_id, fingerprint, status) VALUES (?, ?, ?, 'PENDING')"
            )->execute([$tenantId, $key, $fingerprint]);
        } catch (PDOException $e) {
            if (!self::isUniqueViolation($e)) {
                throw $e;
            }
            return $this->replay($tenantId, $key, $fingerprint);
        }

        try {
            $result = $mutate();
        } catch (\Throwable $e) {
            $this->release($tenantId, $key);
            throw $e;
        }
        if ($result['status'] >= 400) {
            // Failures are not recorded, so the key can be reused once the cause is fixed.
            $this->release($tenantId, $key);
            return $result + ['replayed' => false];
        }
        $this->pdo->prepare(
            "UPDATE stock_mutation_keys SET status = 'COMPLETED', response_status = ?, response_body = ?, completed_at = CURRENT_TIMESTAMP
             WHERE tenant_id = ? AND mutation_id = ?"
        )->execute([$result['status'], $result['content'], $tenantId, $key]);
        return $result + ['replayed' => false];
    }

    private function replay(string $tenantId, string $key, string $fingerprint): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT fingerprint, status, response_status, response_body FROM stock_mutation_keys WHERE tenant_id = ? AND mutation_id = ?'
        );
        $stmt->execute([$tenantId, $key]);
        $prior = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($prior === false) {
            throw new IdempotencyConflictException(409, 'Idempotency key is being released; retry the request');
        }
        if ($prior['fingerprint'] !== $fingerprint) {
            throw new IdempotencyConflictException(422, 'Idempotency key was already used for a different request');
        }
        if ($prior['status'] !== 'COMPLETED') {
            throw new IdempotencyConflictException(409, 'A request with this idempotency key is still in progress');
        }
        return [
            'status' => (int)($prior['response_status'] ?? 200),
            'content' => (string)($prior['response_body'] ?? ''),
            'replayed' => true,
        ];
    }

    private function release(string $tenantId, string $key): void
    {
        $this->pdo->prepare('DELETE FROM stock_mutation_keys WHERE tenant_id = ? AND mutation_id = ?')
            ->execute([$tenantId, $key]);
    }

    private static function isUniqueViolation(PDOException $e): bool
    {
        // 23505: PostgreSQL unique_violation; 23000: integrity constraint (SQLite, MySQL).
        return in_array((string)$e->getCode(), ['23505', '23000'], true)
            || in_array((string)($e->errorInfo[0] ?? ''), ['23505', '23000'], true);
    }
}
