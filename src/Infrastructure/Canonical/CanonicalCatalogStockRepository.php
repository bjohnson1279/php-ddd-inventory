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

class CanonicalCatalogStockRepository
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

    public function receiveStock(
        string $tenantId,
        string $variantId,
        string $locationId,
        string|int|float $quantity,
        string $mutationId,
        string $reason = 'receive',
        ?int $expectedVersion = null
    ): array {
        $qtyFloat = (float)$quantity;
        if ($qtyFloat <= 0) {
            throw new InvalidArgumentException('receive quantity must be positive');
        }
        $qtyStr = (string)$quantity;

        return $this->withTenantTx($tenantId, function (PDO $pdo) use (
            $tenantId, $variantId, $locationId, $qtyStr, $mutationId, $reason, $expectedVersion
        ) {
            $mv = $pdo->prepare(
                "SELECT id FROM {$this->tbl('stock_movements')} WHERE tenant_id = :tenant_id AND mutation_id = :mutation_id"
            );
            $mv->execute([':tenant_id' => $tenantId, ':mutation_id' => $mutationId]);
            if ($mv->fetch(PDO::FETCH_ASSOC)) {
                return $this->loadStockInTx($pdo, $tenantId, $variantId, $locationId);
            }

            $cur = $pdo->prepare(
                "SELECT quantity, allocated, in_transit, version FROM {$this->tbl('stock')}
                 WHERE tenant_id = :tenant_id AND variant_id = :variant_id AND location_id = :location_id FOR UPDATE"
            );
            $cur->execute([':tenant_id' => $tenantId, ':variant_id' => $variantId, ':location_id' => $locationId]);
            $row = $cur->fetch(PDO::FETCH_ASSOC);

            if (!$row) {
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
                    ':qty' => $qtyStr,
                ]);
            } else {
                $currentVersion = (int)$row['version'];
                if ($expectedVersion !== null && $currentVersion !== $expectedVersion) {
                    throw new OptimisticConcurrencyException("Version mismatch: expected {$expectedVersion}, actual {$currentVersion}");
                }
                $pdo->prepare(
                    "UPDATE {$this->tbl('stock')}
                     SET quantity = quantity + CAST(:qty AS numeric), version = version + 1
                     WHERE tenant_id = :tenant_id AND variant_id = :variant_id AND location_id = :location_id AND version = :version"
                )->execute([
                    ':qty' => $qtyStr,
                    ':tenant_id' => $tenantId,
                    ':variant_id' => $variantId,
                    ':location_id' => $locationId,
                    ':version' => $currentVersion,
                ]);
            }

            $pdo->prepare(
                "INSERT INTO {$this->tbl('stock_movements')}
                 (tenant_id, id, mutation_id, variant_id, location_id, quantity_delta, reason)
                 VALUES (:tenant_id, :id, :mutation_id, :variant_id, :location_id, CAST(:delta AS numeric), :reason)"
            )->execute([
                ':tenant_id' => $tenantId,
                ':id' => Uuid::uuid4()->toString(),
                ':mutation_id' => $mutationId,
                ':variant_id' => $variantId,
                ':location_id' => $locationId,
                ':delta' => $qtyStr,
                ':reason' => $reason,
            ]);

            return $this->loadStockInTx($pdo, $tenantId, $variantId, $locationId);
        });
    }

    public function dispatchStock(
        string $tenantId,
        string $variantId,
        string $locationId,
        string|int|float $quantity,
        string $mutationId,
        string $reason = 'dispatch',
        ?int $expectedVersion = null
    ): array {
        $qtyFloat = (float)$quantity;
        if ($qtyFloat <= 0) {
            throw new InvalidArgumentException('dispatch quantity must be positive');
        }
        $qtyStr = (string)$quantity;

        return $this->withTenantTx($tenantId, function (PDO $pdo) use (
            $tenantId, $variantId, $locationId, $qtyFloat, $qtyStr, $mutationId, $reason, $expectedVersion
        ) {
            $mv = $pdo->prepare(
                "SELECT id FROM {$this->tbl('stock_movements')} WHERE tenant_id = :tenant_id AND mutation_id = :mutation_id"
            );
            $mv->execute([':tenant_id' => $tenantId, ':mutation_id' => $mutationId]);
            if ($mv->fetch(PDO::FETCH_ASSOC)) {
                return $this->loadStockInTx($pdo, $tenantId, $variantId, $locationId);
            }

            $cur = $pdo->prepare(
                "SELECT quantity, allocated, in_transit, version FROM {$this->tbl('stock')}
                 WHERE tenant_id = :tenant_id AND variant_id = :variant_id AND location_id = :location_id FOR UPDATE"
            );
            $cur->execute([':tenant_id' => $tenantId, ':variant_id' => $variantId, ':location_id' => $locationId]);
            $row = $cur->fetch(PDO::FETCH_ASSOC);

            if (!$row) {
                throw new InsufficientStockException('No stock record found for variant/location');
            }
            $currentVersion = (int)$row['version'];
            if ($expectedVersion !== null && $currentVersion !== $expectedVersion) {
                throw new OptimisticConcurrencyException("Version mismatch: expected {$expectedVersion}, actual {$currentVersion}");
            }
            $available = (float)$row['quantity'] - (float)$row['allocated'];
            if ($available < $qtyFloat) {
                throw new InsufficientStockException("Insufficient available stock: requested {$qtyFloat}, available {$available}");
            }

            $pdo->prepare(
                "UPDATE {$this->tbl('stock')}
                 SET quantity = quantity - CAST(:qty AS numeric), version = version + 1
                 WHERE tenant_id = :tenant_id AND variant_id = :variant_id AND location_id = :location_id AND version = :version"
            )->execute([
                ':qty' => $qtyStr,
                ':tenant_id' => $tenantId,
                ':variant_id' => $variantId,
                ':location_id' => $locationId,
                ':version' => $currentVersion,
            ]);

            $pdo->prepare(
                "INSERT INTO {$this->tbl('stock_movements')}
                 (tenant_id, id, mutation_id, variant_id, location_id, quantity_delta, reason)
                 VALUES (:tenant_id, :id, :mutation_id, :variant_id, :location_id, -(CAST(:delta AS numeric)), :reason)"
            )->execute([
                ':tenant_id' => $tenantId,
                ':id' => Uuid::uuid4()->toString(),
                ':mutation_id' => $mutationId,
                ':variant_id' => $variantId,
                ':location_id' => $locationId,
                ':delta' => $qtyStr,
                ':reason' => $reason,
            ]);

            return $this->loadStockInTx($pdo, $tenantId, $variantId, $locationId);
        });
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
