<?php

declare(strict_types=1);

namespace InventoryApp\Infrastructure\Canonical;

use InvalidArgumentException;
use PDO;
use Ramsey\Uuid\Uuid;
use RuntimeException;

class CanonicalStorageException extends RuntimeException {}
class OptimisticConcurrencyException extends CanonicalStorageException {}
class InsufficientStockException extends CanonicalStorageException {}
/** A key that was already used for a different stock mutation (HTTP 422). */
class IdempotencyKeyReuseException extends CanonicalStorageException {}
/** A missing, blank or over-long idempotency key (HTTP 400). */
class InvalidIdempotencyKeyException extends CanonicalStorageException {}

class CanonicalCatalogStockRepository
{
    private const RESERVED_SCHEMAS = ['public', 'pg_catalog', 'information_schema'];
    public const IDEMPOTENCY_KEY_MAX_LENGTH = 100;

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

    /**
     * @template T
     * @param callable(PDO): T $fn
     * @return T
     */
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

    public function ensureTenantAndLocation(
        string $tenantId,
        string $tenantName,
        string $locationId,
        string $locationName
    ): void {
        $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $tenantName, $locationId, $locationName) {
            $pdo->prepare("INSERT INTO {$this->tbl('tenants')} (id, name) VALUES (:id, :name) ON CONFLICT (id) DO NOTHING")
                ->execute([':id' => $tenantId, ':name' => $tenantName]);
            $pdo->prepare("INSERT INTO {$this->tbl('locations')} (tenant_id, id, name) VALUES (:tenant_id, :id, :name) ON CONFLICT (tenant_id, id) DO NOTHING")
                ->execute([':tenant_id' => $tenantId, ':id' => $locationId, ':name' => $locationName]);
        });
    }

    public function upsertProductAndVariant(
        string $tenantId,
        string $productId,
        string $productName,
        string $variantId,
        string $sku,
        string $variantName,
        int $priceCents,
        string $currency = 'USD',
        string $baseUnit = 'each',
        ?string $description = null
    ): void {
        $this->withTenantTx($tenantId, function (PDO $pdo) use (
            $tenantId, $productId, $productName, $variantId, $sku, $variantName, $priceCents, $currency, $baseUnit, $description
        ) {
            $pdo->prepare(
                "INSERT INTO {$this->tbl('products')} (tenant_id, id, name, description)
                 VALUES (:tenant_id, :id, :name, :description)
                 ON CONFLICT (tenant_id, id) DO UPDATE SET name = EXCLUDED.name, description = EXCLUDED.description"
            )->execute([
                ':tenant_id' => $tenantId,
                ':id' => $productId,
                ':name' => $productName,
                ':description' => $description,
            ]);

            $pdo->prepare(
                "INSERT INTO {$this->tbl('variants')}
                 (tenant_id, id, product_id, sku, name, base_unit, price_cents, currency)
                 VALUES (:tenant_id, :id, :product_id, :sku, :name, :base_unit, :price_cents, :currency)
                 ON CONFLICT (tenant_id, id) DO UPDATE SET
                   sku = EXCLUDED.sku, name = EXCLUDED.name, base_unit = EXCLUDED.base_unit,
                   price_cents = EXCLUDED.price_cents, currency = EXCLUDED.currency"
            )->execute([
                ':tenant_id' => $tenantId,
                ':id' => $variantId,
                ':product_id' => $productId,
                ':sku' => $sku,
                ':name' => $variantName,
                ':base_unit' => $baseUnit,
                ':price_cents' => $priceCents,
                ':currency' => strtoupper($currency),
            ]);
        });
    }

    public function assignBarcode(
        string $tenantId,
        string $value,
        string $variantId,
        bool $isPrimary = false
    ): void {
        $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $value, $variantId, $isPrimary) {
            if ($isPrimary) {
                $pdo->prepare(
                    "UPDATE {$this->tbl('barcodes')} SET is_primary = false
                     WHERE tenant_id = :tenant_id AND variant_id = :variant_id AND is_primary = true"
                )->execute([':tenant_id' => $tenantId, ':variant_id' => $variantId]);
            }
            $pdo->prepare(
                "INSERT INTO {$this->tbl('barcodes')} (tenant_id, value, variant_id, is_primary)
                 VALUES (:tenant_id, :value, :variant_id, :is_primary)
                 ON CONFLICT (tenant_id, value) DO UPDATE SET
                   variant_id = EXCLUDED.variant_id, is_primary = EXCLUDED.is_primary"
            )->execute([
                ':tenant_id' => $tenantId,
                ':value' => $value,
                ':variant_id' => $variantId,
                ':is_primary' => $isPrimary ? 'true' : 'false',
            ]);
        });
    }

    public function getStockBySku(string $tenantId, string $sku, string $locationId): ?array
    {
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $sku, $locationId) {
            $stmt = $pdo->prepare(
                "SELECT s.tenant_id, s.variant_id, v.sku, s.location_id,
                        s.quantity, s.allocated, s.in_transit, s.version
                 FROM {$this->tbl('stock')} s
                 JOIN {$this->tbl('variants')} v
                   ON s.tenant_id = v.tenant_id AND s.variant_id = v.id
                 WHERE s.tenant_id = :tenant_id AND v.sku = :sku AND s.location_id = :location_id"
            );
            $stmt->execute([':tenant_id' => $tenantId, ':sku' => $sku, ':location_id' => $locationId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row ? $this->mapStockRow($row) : null;
        });
    }

    /**
     * Receives stock under an idempotency key ($mutationId). The first call applies the change and
     * records the resulting quantity and version on its movement. A retry with the same key returns
     * that recorded outcome with 'replayed' => true and changes nothing; a key already used for a
     * different variant, location or quantity throws IdempotencyKeyReuseException.
     */
    public function receiveStock(
        string $tenantId,
        string $variantId,
        string $locationId,
        string|int|float $quantity,
        string $mutationId,
        string $reason = 'receive',
        ?int $expectedVersion = null
    ): array {
        return $this->applyMovement('receive', $tenantId, $variantId, $locationId, $quantity, $mutationId, $reason, $expectedVersion);
    }

    /** Dispatches stock under an idempotency key; see receiveStock for the replay contract. */
    public function dispatchStock(
        string $tenantId,
        string $variantId,
        string $locationId,
        string|int|float $quantity,
        string $mutationId,
        string $reason = 'dispatch',
        ?int $expectedVersion = null
    ): array {
        return $this->applyMovement('dispatch', $tenantId, $variantId, $locationId, $quantity, $mutationId, $reason, $expectedVersion);
    }

    /** @return array{variantId: string, sku: string}|null */
    public function findVariantByBarcode(string $tenantId, string $value): ?array
    {
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $value) {
            $stmt = $pdo->prepare(
                "SELECT b.variant_id, v.sku FROM {$this->tbl('barcodes')} b
                 JOIN {$this->tbl('variants')} v ON v.tenant_id = b.tenant_id AND v.id = b.variant_id
                 WHERE b.tenant_id = :tenant_id AND b.value = :value"
            );
            $stmt->execute([':tenant_id' => $tenantId, ':value' => $value]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row ? ['variantId' => (string)$row['variant_id'], 'sku' => (string)$row['sku']] : null;
        });
    }

    /** Trims a caller's idempotency key and refuses one that is missing, blank or too long. */
    public static function normalizeIdempotencyKey(mixed $raw): string
    {
        $key = is_string($raw) ? trim($raw) : '';
        if ($key === '') {
            throw new InvalidIdempotencyKeyException('An Idempotency-Key header (or mutationId) is required for stock mutations');
        }
        if (strlen($key) > self::IDEMPOTENCY_KEY_MAX_LENGTH) {
            throw new InvalidIdempotencyKeyException('Idempotency key must be at most ' . self::IDEMPOTENCY_KEY_MAX_LENGTH . ' characters');
        }
        return $key;
    }

    private function applyMovement(
        string $direction,
        string $tenantId,
        string $variantId,
        string $locationId,
        string|int|float $quantity,
        string $mutationId,
        string $reason,
        ?int $expectedVersion
    ): array {
        $key = self::normalizeIdempotencyKey($mutationId);
        if (!is_numeric($quantity) || (float)$quantity <= 0 || !is_finite((float)$quantity)) {
            throw new InvalidArgumentException("{$direction} quantity must be positive");
        }
        $qtyFloat = (float)$quantity;
        $qtyStr = trim((string)$quantity);
        $delta = $direction === 'receive' ? $qtyStr : '-' . $qtyStr;

        return $this->withTenantTx($tenantId, function (PDO $pdo) use (
            $direction, $tenantId, $variantId, $locationId, $qtyFloat, $delta, $key, $reason, $expectedVersion
        ) {
            // Serializes every request that carries this key, so a retry racing its original waits
            // for it and then replays instead of failing on the unique (tenant_id, mutation_id) key.
            $pdo->prepare('SELECT pg_advisory_xact_lock(hashtextextended(:lock_key, 0))')
                ->execute([':lock_key' => "stock-mutation:{$tenantId}:{$key}"]);

            $mv = $pdo->prepare(
                "SELECT variant_id, location_id, quantity_after, version_after,
                        quantity_delta = CAST(:delta AS numeric(20,6)) AS same_delta
                 FROM {$this->tbl('stock_movements')} WHERE tenant_id = :tenant_id AND mutation_id = :mutation_id"
            );
            $mv->execute([':delta' => $delta, ':tenant_id' => $tenantId, ':mutation_id' => $key]);
            $prior = $mv->fetch(PDO::FETCH_ASSOC);
            if ($prior) {
                return $this->replay($pdo, $tenantId, $variantId, $locationId, $key, $prior);
            }

            $cur = $pdo->prepare(
                "SELECT quantity, allocated, in_transit, version FROM {$this->tbl('stock')}
                 WHERE tenant_id = :tenant_id AND variant_id = :variant_id AND location_id = :location_id FOR UPDATE"
            );
            $cur->execute([':tenant_id' => $tenantId, ':variant_id' => $variantId, ':location_id' => $locationId]);
            $row = $cur->fetch(PDO::FETCH_ASSOC);

            if (!$row) {
                if ($direction === 'dispatch') {
                    throw new InsufficientStockException('No stock record found for variant/location');
                }
                if ($expectedVersion !== null && $expectedVersion !== 0) {
                    throw new OptimisticConcurrencyException("Expected version {$expectedVersion}, but stock row does not exist");
                }
                $pdo->prepare(
                    "INSERT INTO {$this->tbl('stock')}
                     (tenant_id, variant_id, location_id, quantity, allocated, in_transit, version)
                     VALUES (:tenant_id, :variant_id, :location_id, CAST(:qty AS numeric), 0, 0, 1)"
                )->execute([
                    ':tenant_id' => $tenantId,
                    ':variant_id' => $variantId,
                    ':location_id' => $locationId,
                    ':qty' => $delta,
                ]);
            } else {
                $currentVersion = (int)$row['version'];
                if ($expectedVersion !== null && $currentVersion !== $expectedVersion) {
                    throw new OptimisticConcurrencyException("Version mismatch: expected {$expectedVersion}, actual {$currentVersion}");
                }
                if ($direction === 'dispatch') {
                    $available = (float)$row['quantity'] - (float)$row['allocated'];
                    if ($available < $qtyFloat) {
                        throw new InsufficientStockException("Insufficient available stock: requested {$qtyFloat}, available {$available}");
                    }
                }
                $pdo->prepare(
                    "UPDATE {$this->tbl('stock')}
                     SET quantity = quantity + CAST(:delta AS numeric), version = version + 1
                     WHERE tenant_id = :tenant_id AND variant_id = :variant_id AND location_id = :location_id AND version = :version"
                )->execute([
                    ':delta' => $delta,
                    ':tenant_id' => $tenantId,
                    ':variant_id' => $variantId,
                    ':location_id' => $locationId,
                    ':version' => $currentVersion,
                ]);
            }

            $after = $this->loadStockInTx($pdo, $tenantId, $variantId, $locationId);
            $pdo->prepare(
                "INSERT INTO {$this->tbl('stock_movements')}
                 (tenant_id, id, mutation_id, variant_id, location_id, quantity_delta, reason, quantity_after, version_after)
                 VALUES (:tenant_id, :id, :mutation_id, :variant_id, :location_id, CAST(:delta AS numeric), :reason,
                         CAST(:quantity_after AS numeric), :version_after)"
            )->execute([
                ':tenant_id' => $tenantId,
                ':id' => Uuid::uuid4()->toString(),
                ':mutation_id' => $key,
                ':variant_id' => $variantId,
                ':location_id' => $locationId,
                ':delta' => $delta,
                ':reason' => $reason,
                ':quantity_after' => $after['quantity'],
                ':version_after' => $after['version'],
            ]);

            return $after + ['mutationId' => $key, 'replayed' => false];
        });
    }

    private function replay(PDO $pdo, string $tenantId, string $variantId, string $locationId, string $key, array $prior): array
    {
        $sameDelta = $prior['same_delta'] === true || $prior['same_delta'] === 't' || $prior['same_delta'] === 1 || $prior['same_delta'] === '1';
        if ((string)$prior['variant_id'] !== $variantId || (string)$prior['location_id'] !== $locationId || !$sameDelta) {
            throw new IdempotencyKeyReuseException("Idempotency key {$key} was already used for a different stock mutation");
        }
        $current = $this->loadStockInTx($pdo, $tenantId, $variantId, $locationId);
        if ($prior['quantity_after'] !== null) {
            $current['quantity'] = (string)$prior['quantity_after'];
            $current['version'] = (int)$prior['version_after'];
        }
        // A movement recorded before migration 0007 has no outcome: the current row is returned.
        return $current + ['mutationId' => $key, 'replayed' => true];
    }

    public function listMovements(string $tenantId, string $variantId, ?string $locationId = null): array
    {
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $variantId, $locationId) {
            $sql = "SELECT id, mutation_id, variant_id, location_id, quantity_delta, reason, occurred_at
                    FROM {$this->tbl('stock_movements')}
                    WHERE tenant_id = :tenant_id AND variant_id = :variant_id";
            $params = [':tenant_id' => $tenantId, ':variant_id' => $variantId];
            if ($locationId !== null) {
                $sql .= ' AND location_id = :location_id';
                $params[':location_id'] = $locationId;
            }
            $sql .= ' ORDER BY occurred_at ASC, id ASC';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        });
    }

    private function loadStockInTx(PDO $pdo, string $tenantId, string $variantId, string $locationId): array
    {
        $stmt = $pdo->prepare(
            "SELECT s.tenant_id, s.variant_id, v.sku, s.location_id,
                    s.quantity, s.allocated, s.in_transit, s.version
             FROM {$this->tbl('stock')} s
             JOIN {$this->tbl('variants')} v
               ON s.tenant_id = v.tenant_id AND s.variant_id = v.id
             WHERE s.tenant_id = :tenant_id AND s.variant_id = :variant_id AND s.location_id = :location_id"
        );
        $stmt->execute([':tenant_id' => $tenantId, ':variant_id' => $variantId, ':location_id' => $locationId]);
        return $this->mapStockRow($stmt->fetch(PDO::FETCH_ASSOC));
    }

    private function mapStockRow(array $row): array
    {
        return [
            'tenantId' => (string)$row['tenant_id'],
            'variantId' => (string)$row['variant_id'],
            'sku' => (string)$row['sku'],
            'locationId' => (string)$row['location_id'],
            'quantity' => (string)$row['quantity'],
            'allocated' => (string)$row['allocated'],
            'inTransit' => (string)$row['in_transit'],
            'version' => (int)$row['version'],
        ];
    }
}
