<?php

declare(strict_types=1);

namespace InventoryApp\Infrastructure\Canonical;

use InvalidArgumentException;
use PDO;
use Ramsey\Uuid\Uuid;
use RuntimeException;

class CycleCountNotFoundException extends RuntimeException {}
class CycleCountStateException extends RuntimeException {}

/**
 * Explicit `inventory.*` repository for migration 0005 (cycle_counts, cycle_count_lines).
 *
 * Every call runs in one transaction with `inventory.tenant_id` set locally, so forced RLS
 * scopes reads and rejects writes for any other tenant. The tenant always comes from the
 * caller's authenticated identity; nothing here accepts a tenant from request input.
 */
class CanonicalCycleCountRepository
{
    private const RESERVED_SCHEMAS = ['public', 'pg_catalog', 'information_schema'];
    private const ABC_CLASSES = ['A', 'B', 'C'];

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

    public function start(
        string $tenantId,
        string $id,
        string $name,
        string $abcClass = 'A',
        ?string $zone = null,
        bool $isBlind = false,
        ?string $locationId = null,
        ?string $createdBy = null
    ): array {
        $name = trim($name);
        if ($id === '' || $name === '') {
            throw new InvalidArgumentException('cycle count id and name are required');
        }
        $abcClass = strtoupper($abcClass);
        if (!in_array($abcClass, self::ABC_CLASSES, true)) {
            throw new InvalidArgumentException('abcClass must be A, B or C');
        }

        return $this->withTenantTx($tenantId, function (PDO $pdo) use (
            $tenantId, $id, $name, $abcClass, $zone, $isBlind, $locationId, $createdBy
        ) {
            $stmt = $pdo->prepare(
                "INSERT INTO {$this->tbl('cycle_counts')}
                 (tenant_id, id, name, status, abc_class, zone, location_id, is_blind, created_by)
                 VALUES (:tenant_id, :id, :name, 'PENDING', :abc_class, :zone, :location_id, :is_blind, :created_by)
                 RETURNING " . self::COLUMNS
            );
            $stmt->bindValue(':tenant_id', $tenantId);
            $stmt->bindValue(':id', $id);
            $stmt->bindValue(':name', $name);
            $stmt->bindValue(':abc_class', $abcClass);
            $stmt->bindValue(':zone', $zone);
            $stmt->bindValue(':location_id', $locationId);
            $stmt->bindValue(':is_blind', $isBlind, PDO::PARAM_BOOL);
            $stmt->bindValue(':created_by', $createdBy);
            $stmt->execute();
            return $this->mapCount($stmt->fetch(PDO::FETCH_ASSOC));
        });
    }

    public function list(string $tenantId): array
    {
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId) {
            $stmt = $pdo->prepare(
                'SELECT ' . self::COLUMNS . " FROM {$this->tbl('cycle_counts')}
                 WHERE tenant_id = :tenant_id ORDER BY created_at DESC, id ASC"
            );
            $stmt->execute([':tenant_id' => $tenantId]);
            return array_map(fn (array $r) => $this->mapCount($r), $stmt->fetchAll(PDO::FETCH_ASSOC));
        });
    }

    /**
     * Records counted lines and reconciles stock to the counted quantity in one transaction.
     *
     * @param array<int, array{sku: string, countedQuantity: int|float|string, locationId?: ?string}> $lines
     * @return array{count: array, lines: array<int, array>}
     */
    public function submit(string $tenantId, string $id, array $lines): array
    {
        if ($id === '') {
            throw new InvalidArgumentException('cycle count id is required');
        }
        $normalized = [];
        foreach ($lines as $line) {
            $sku = is_array($line) && is_string($line['sku'] ?? null) ? trim($line['sku']) : '';
            $qty = is_array($line) ? ($line['countedQuantity'] ?? null) : null;
            if ($sku === '' || !is_numeric($qty) || (float)$qty < 0) {
                throw new InvalidArgumentException('each counted line needs a sku and a nonnegative countedQuantity');
            }
            $normalized[] = [
                'sku' => $sku,
                'counted' => (string)$qty,
                'locationId' => is_string($line['locationId'] ?? null) && $line['locationId'] !== '' ? $line['locationId'] : null,
            ];
        }

        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $id, $normalized) {
            $head = $pdo->prepare(
                'SELECT ' . self::COLUMNS . " FROM {$this->tbl('cycle_counts')}
                 WHERE tenant_id = :tenant_id AND id = :id FOR UPDATE"
            );
            $head->execute([':tenant_id' => $tenantId, ':id' => $id]);
            $count = $head->fetch(PDO::FETCH_ASSOC);
            if (!$count) {
                throw new CycleCountNotFoundException('Cycle count not found');
            }
            if ($count['status'] !== 'PENDING') {
                throw new CycleCountStateException("Cycle count is {$count['status']}, not PENDING");
            }

            $seen = [];
            $results = [];
            foreach ($normalized as $line) {
                $locationId = $line['locationId'] ?? ($count['location_id'] ?? null) ?? 'default';

                $v = $pdo->prepare(
                    "SELECT id FROM {$this->tbl('variants')} WHERE tenant_id = :tenant_id AND sku = :sku"
                );
                $v->execute([':tenant_id' => $tenantId, ':sku' => $line['sku']]);
                $variantId = $v->fetchColumn();
                if ($variantId === false) {
                    throw new CycleCountNotFoundException("Unknown SKU: {$line['sku']}");
                }
                $key = $variantId . "\0" . $locationId;
                if (isset($seen[$key])) {
                    throw new InvalidArgumentException("Duplicate counted line for SKU {$line['sku']} at {$locationId}");
                }
                $seen[$key] = true;

                $cur = $pdo->prepare(
                    "SELECT quantity, allocated, version FROM {$this->tbl('stock')}
                     WHERE tenant_id = :tenant_id AND variant_id = :variant_id AND location_id = :location_id FOR UPDATE"
                );
                $cur->execute([':tenant_id' => $tenantId, ':variant_id' => $variantId, ':location_id' => $locationId]);
                $stock = $cur->fetch(PDO::FETCH_ASSOC);

                $previous = $stock ? (string)$stock['quantity'] : '0';
                if ($stock && (float)$line['counted'] < (float)$stock['allocated']) {
                    throw new CycleCountStateException(
                        "Counted quantity for SKU {$line['sku']} is below its allocated quantity"
                    );
                }

                if ($stock) {
                    $pdo->prepare(
                        "UPDATE {$this->tbl('stock')}
                         SET quantity = CAST(:counted AS numeric), version = version + 1
                         WHERE tenant_id = :tenant_id AND variant_id = :variant_id AND location_id = :location_id
                           AND version = :version"
                    )->execute([
                        ':counted' => $line['counted'],
                        ':tenant_id' => $tenantId,
                        ':variant_id' => $variantId,
                        ':location_id' => $locationId,
                        ':version' => (int)$stock['version'],
                    ]);
                } else {
                    $pdo->prepare(
                        "INSERT INTO {$this->tbl('stock')} (tenant_id, variant_id, location_id, quantity, version)
                         VALUES (:tenant_id, :variant_id, :location_id, CAST(:counted AS numeric), 1)"
                    )->execute([
                        ':tenant_id' => $tenantId,
                        ':variant_id' => $variantId,
                        ':location_id' => $locationId,
                        ':counted' => $line['counted'],
                    ]);
                }

                $movementId = null;
                if (!self::sameDecimal($line['counted'], $previous)) {
                    $movementId = Uuid::uuid4()->toString();
                    $pdo->prepare(
                        "INSERT INTO {$this->tbl('stock_movements')}
                         (tenant_id, id, mutation_id, variant_id, location_id, quantity_delta, reason)
                         VALUES (:tenant_id, :id, :mutation_id, :variant_id, :location_id,
                                 CAST(:counted AS numeric) - CAST(:previous AS numeric), 'cycle_count')"
                    )->execute([
                        ':tenant_id' => $tenantId,
                        ':id' => $movementId,
                        ':mutation_id' => 'cycle-count-' . substr(hash('sha256', $id . "\0" . $key), 0, 48),
                        ':variant_id' => $variantId,
                        ':location_id' => $locationId,
                        ':counted' => $line['counted'],
                        ':previous' => $previous,
                    ]);
                }

                $pdo->prepare(
                    "INSERT INTO {$this->tbl('cycle_count_lines')}
                     (tenant_id, cycle_count_id, variant_id, location_id, previous_quantity, counted_quantity, stock_movement_id)
                     VALUES (:tenant_id, :cycle_count_id, :variant_id, :location_id,
                             CAST(:previous AS numeric), CAST(:counted AS numeric), :movement_id)"
                )->execute([
                    ':tenant_id' => $tenantId,
                    ':cycle_count_id' => $id,
                    ':variant_id' => $variantId,
                    ':location_id' => $locationId,
                    ':previous' => $previous,
                    ':counted' => $line['counted'],
                    ':movement_id' => $movementId,
                ]);

                $results[] = [
                    'sku' => $line['sku'],
                    'variantId' => (string)$variantId,
                    'locationId' => $locationId,
                    'previousQuantity' => $previous,
                    'countedQuantity' => $line['counted'],
                    'stockMovementId' => $movementId,
                ];
            }

            $done = $pdo->prepare(
                "UPDATE {$this->tbl('cycle_counts')}
                 SET status = 'COMPLETED', completed_at = now(), version = version + 1
                 WHERE tenant_id = :tenant_id AND id = :id
                 RETURNING " . self::COLUMNS
            );
            $done->execute([':tenant_id' => $tenantId, ':id' => $id]);

            return ['count' => $this->mapCount($done->fetch(PDO::FETCH_ASSOC)), 'lines' => $results];
        });
    }

    /** Compares two nonnegative decimal strings without float rounding. */
    private static function sameDecimal(string $a, string $b): bool
    {
        $norm = static function (string $v): string {
            $v = trim($v);
            if (stripos($v, 'e') !== false) {
                $v = sprintf('%.6F', (float)$v);
            }
            [$int, $frac] = array_pad(explode('.', $v, 2), 2, '');
            $int = ltrim($int, '+0');
            $frac = rtrim($frac, '0');
            return ($int === '' ? '0' : $int) . ($frac === '' ? '' : '.' . $frac);
        };
        return $norm($a) === $norm($b);
    }

    private const COLUMNS = 'tenant_id, id, name, status, abc_class, zone, location_id, is_blind, created_by, '
        . 'created_at, completed_at, version';

    private function mapCount(array $r): array
    {
        return [
            'id' => (string)$r['id'],
            'tenantId' => (string)$r['tenant_id'],
            'name' => (string)$r['name'],
            'status' => (string)$r['status'],
            'abcClass' => (string)$r['abc_class'],
            'zone' => $r['zone'] !== null ? (string)$r['zone'] : null,
            'locationId' => $r['location_id'] !== null ? (string)$r['location_id'] : null,
            'isBlindCount' => filter_var($r['is_blind'], FILTER_VALIDATE_BOOLEAN),
            'createdBy' => $r['created_by'] !== null ? (string)$r['created_by'] : null,
            'createdAt' => (string)$r['created_at'],
            'completedAt' => $r['completed_at'] !== null ? (string)$r['completed_at'] : null,
            'version' => (int)$r['version'],
        ];
    }
}
