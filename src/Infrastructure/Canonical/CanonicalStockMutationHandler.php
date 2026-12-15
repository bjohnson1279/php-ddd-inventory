<?php

declare(strict_types=1);

namespace InventoryApp\Infrastructure\Canonical;

use InvalidArgumentException;
use PDO;

/**
 * Transport-neutral, idempotent stock mutations for STORAGE_MODE=canonical.
 *
 * Every call needs an idempotency key: the Idempotency-Key header, or mutationId in the body. When
 * both are sent they must match. The first call with a key applies the change; a retry with the
 * same key and the same request answers 200 with the original outcome, replayed true and an
 * Idempotent-Replayed: true header, and changes nothing. A key reused for a different request
 * answers 422. The tenant comes from the verified token; a body tenantId naming another tenant is
 * refused with 403. Results are ['status' => int, 'body' => array, 'headers' => array].
 */
final class CanonicalStockMutationHandler
{
    public const IDEMPOTENCY_KEY_HEADER = 'Idempotency-Key';
    public const IDEMPOTENT_REPLAYED_HEADER = 'Idempotent-Replayed';

    /** Scan contexts that move stock, and the direction each one moves it. */
    private const SCAN_DIRECTIONS = ['receiving' => 'receive', 'receive' => 'receive', 'pos' => 'dispatch', 'dispatch' => 'dispatch'];

    public function __construct(private readonly CanonicalCatalogStockRepository $repo)
    {
    }

    public static function forPdo(PDO $pdo, string $schema = 'inventory'): self
    {
        return new self(new CanonicalCatalogStockRepository($pdo, $schema));
    }

    /** Scans and direct stock mutations use the shared schema only with STORAGE_MODE=canonical. */
    public static function enabled(?array $env = null): bool
    {
        $mode = $env !== null ? ($env['STORAGE_MODE'] ?? '') : (getenv('STORAGE_MODE') ?: '');
        return strtolower(trim((string)$mode)) === 'canonical';
    }

    /** @return array{0: ?string, 1: ?array} the key, or an error result */
    public static function keyFrom(mixed $headerKey, array $body): array
    {
        $fromHeader = is_string($headerKey) && trim($headerKey) !== '' ? trim($headerKey) : null;
        $raw = $body['mutationId'] ?? $body['idempotencyKey'] ?? null;
        $fromBody = is_string($raw) && trim($raw) !== '' ? trim($raw) : null;
        if ($fromHeader !== null && $fromBody !== null && $fromHeader !== $fromBody) {
            return [null, self::error(400, 'Idempotency-Key header and mutationId disagree')];
        }
        return [$fromHeader ?? $fromBody, null];
    }

    public function mutate(string $direction, ?string $authTenantId, mixed $headerKey, array $body): array
    {
        if (($denied = self::guard($authTenantId, $body)) !== null) {
            return $denied;
        }
        [$key, $error] = self::keyFrom($headerKey, $body);
        if ($error !== null) {
            return $error;
        }
        if (!is_string($body['variantId'] ?? null) || !is_string($body['locationId'] ?? null)) {
            return self::error(400, 'variantId and locationId are required');
        }
        try {
            $stock = $this->move(
                $direction,
                (string)$authTenantId,
                $body['variantId'],
                $body['locationId'],
                $body['quantity'] ?? null,
                (string)$key,
                (string)($body['reason'] ?? $direction),
                isset($body['expectedVersion']) ? (int)$body['expectedVersion'] : null
            );
        } catch (\Throwable $e) {
            return self::fromError($e);
        }
        return self::ok($stock);
    }

    /**
     * Applies a barcode scan: receiving receives and pos dispatches scannedAmount of the scanned
     * variant at locationId. Accepts the client's scan body.
     */
    public function scan(?string $authTenantId, mixed $headerKey, array $body): array
    {
        if (($denied = self::guard($authTenantId, $body)) !== null) {
            return $denied;
        }
        [$key, $error] = self::keyFrom($headerKey, $body);
        if ($error !== null) {
            return $error;
        }
        $barcode = $body['barcodeValue'] ?? $body['rawScan'] ?? null;
        $context = strtolower((string)($body['context'] ?? ''));
        $direction = self::SCAN_DIRECTIONS[$context] ?? null;
        if (!is_string($barcode) || trim($barcode) === '') {
            return self::error(400, 'barcodeValue is required');
        }
        if ($direction === null) {
            return self::error(400, "Scan context '{$context}' does not move stock; use receiving or pos");
        }
        $amount = $body['scannedAmount'] ?? $body['quantity'] ?? null;
        $location = is_string($body['locationId'] ?? null) && trim($body['locationId']) !== '' ? $body['locationId'] : 'default';
        try {
            $variant = $this->repo->findVariantByBarcode((string)$authTenantId, trim($barcode));
            if ($variant === null) {
                return self::error(404, 'Barcode not registered');
            }
            $stock = $this->move($direction, (string)$authTenantId, $variant['variantId'], $location, $amount, (string)$key, "scan:{$context}", null);
        } catch (\Throwable $e) {
            return self::fromError($e);
        }
        $change = is_numeric($amount) ? (float)$amount : 0.0;
        return self::ok($stock, [
            'status' => $stock['replayed'] ? 'REPLAYED' : 'APPLIED',
            'barcodeValue' => trim($barcode),
            'context' => $context,
            'matchedSku' => $variant['sku'],
            'quantityChange' => $direction === 'receive' ? $change : -$change,
            'referenceId' => $key,
        ]);
    }

    private function move(
        string $direction,
        string $tenantId,
        string $variantId,
        string $locationId,
        mixed $quantity,
        string $key,
        string $reason,
        ?int $expectedVersion
    ): array {
        if (!is_string($quantity) && !is_int($quantity) && !is_float($quantity)) {
            throw new InvalidArgumentException("{$direction} quantity must be positive");
        }
        return $direction === 'receive'
            ? $this->repo->receiveStock($tenantId, $variantId, $locationId, $quantity, $key, $reason, $expectedVersion)
            : $this->repo->dispatchStock($tenantId, $variantId, $locationId, $quantity, $key, $reason, $expectedVersion);
    }

    private static function guard(?string $authTenantId, array $body): ?array
    {
        if ($authTenantId === null || trim($authTenantId) === '') {
            return self::error(401, 'Invalid or missing authenticated tenant context');
        }
        $claimed = $body['tenantId'] ?? $body['tenant_id'] ?? null;
        if ($claimed !== null && $claimed !== '' && $claimed !== $authTenantId) {
            return self::error(403, 'Tenant ID mismatch');
        }
        return null;
    }

    private static function ok(array $stock, array $extra = []): array
    {
        return [
            'status' => 200,
            'body' => array_merge($stock, $extra),
            'headers' => $stock['replayed'] ? [self::IDEMPOTENT_REPLAYED_HEADER => 'true'] : [],
        ];
    }

    private static function error(int $status, string $message): array
    {
        return ['status' => $status, 'body' => ['error' => $message], 'headers' => []];
    }

    private static function fromError(\Throwable $e): array
    {
        if ($e instanceof InvalidIdempotencyKeyException) {
            return self::error(400, $e->getMessage());
        }
        if ($e instanceof IdempotencyKeyReuseException) {
            return self::error(422, $e->getMessage());
        }
        if ($e instanceof OptimisticConcurrencyException || $e instanceof InsufficientStockException) {
            return self::error(409, $e->getMessage());
        }
        if ($e instanceof InvalidArgumentException && str_contains($e->getMessage(), 'quantity must be positive')) {
            return self::error(400, $e->getMessage());
        }
        throw $e;
    }
}
