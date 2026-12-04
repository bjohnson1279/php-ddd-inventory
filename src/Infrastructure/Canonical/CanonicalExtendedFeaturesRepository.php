<?php

declare(strict_types=1);

namespace InventoryApp\Infrastructure\Canonical;

use InvalidArgumentException;
use PDO;
use Ramsey\Uuid\Uuid;
use RuntimeException;

class InsufficientCostLayersException extends RuntimeException {}
class ExtendedEntityNotFoundException extends RuntimeException {}

/**
 * Explicit `inventory.*` repository for migration 0004 (Extended Feature Stores):
 * accounting_periods, cost_layers, lots, serial_numbers, kit_components,
 * suppliers, purchase_orders, purchase_order_lines, transfers, and transfer_lines.
 */
class CanonicalExtendedFeaturesRepository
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

    // ------------------------------------------------------------------
    // Accounting Periods
    // ------------------------------------------------------------------

    public function createAccountingPeriod(
        string $tenantId,
        string $periodId,
        string $name,
        string $startDate,
        string $endDate
    ): array {
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $periodId, $name, $startDate, $endDate) {
            $stmt = $pdo->prepare(
                "INSERT INTO {$this->tbl('accounting_periods')} " .
                "(tenant_id, id, name, start_date, end_date, status) " .
                "VALUES (:tenant_id, :id, :name, CAST(:start_date AS date), CAST(:end_date AS date), 'OPEN') " .
                "RETURNING tenant_id, id, name, start_date::text AS start_date, end_date::text AS end_date, status, closed_at, closed_by"
            );
            $stmt->execute([
                ':tenant_id' => $tenantId,
                ':id' => $periodId,
                ':name' => $name,
                ':start_date' => $startDate,
                ':end_date' => $endDate,
            ]);
            $r = $stmt->fetch(PDO::FETCH_ASSOC);
            return [
                'tenantId' => (string)$r['tenant_id'],
                'id' => (string)$r['id'],
                'name' => (string)$r['name'],
                'startDate' => (string)$r['start_date'],
                'endDate' => (string)$r['end_date'],
                'status' => (string)$r['status'],
                'closedAt' => isset($r['closed_at']) ? (string)$r['closed_at'] : null,
                'closedBy' => isset($r['closed_by']) ? (string)$r['closed_by'] : null,
            ];
        });
    }

    public function closeAccountingPeriod(string $tenantId, string $periodId, string $closedBy): ?array
    {
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $periodId, $closedBy) {
            $stmt = $pdo->prepare(
                "UPDATE {$this->tbl('accounting_periods')} " .
                "SET status = 'CLOSED', closed_at = now(), closed_by = :closed_by " .
                "WHERE tenant_id = :tenant_id AND id = :id " .
                "RETURNING tenant_id, id, name, start_date::text AS start_date, end_date::text AS end_date, status, closed_at, closed_by"
            );
            $stmt->execute([':tenant_id' => $tenantId, ':id' => $periodId, ':closed_by' => $closedBy]);
            $r = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($r === false) {
                return null;
            }
            return [
                'tenantId' => (string)$r['tenant_id'],
                'id' => (string)$r['id'],
                'name' => (string)$r['name'],
                'startDate' => (string)$r['start_date'],
                'endDate' => (string)$r['end_date'],
                'status' => (string)$r['status'],
                'closedAt' => isset($r['closed_at']) ? (string)$r['closed_at'] : null,
                'closedBy' => isset($r['closed_by']) ? (string)$r['closed_by'] : null,
            ];
        });
    }

    public function getAccountingPeriod(string $tenantId, string $periodId): ?array
    {
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $periodId) {
            $stmt = $pdo->prepare(
                "SELECT tenant_id, id, name, start_date::text AS start_date, end_date::text AS end_date, status, closed_at, closed_by " .
                "FROM {$this->tbl('accounting_periods')} WHERE tenant_id = :tenant_id AND id = :id"
            );
            $stmt->execute([':tenant_id' => $tenantId, ':id' => $periodId]);
            $r = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($r === false) {
                return null;
            }
            return [
                'tenantId' => (string)$r['tenant_id'],
                'id' => (string)$r['id'],
                'name' => (string)$r['name'],
                'startDate' => (string)$r['start_date'],
                'endDate' => (string)$r['end_date'],
                'status' => (string)$r['status'],
                'closedAt' => isset($r['closed_at']) ? (string)$r['closed_at'] : null,
                'closedBy' => isset($r['closed_by']) ? (string)$r['closed_by'] : null,
            ];
        });
    }

    // ------------------------------------------------------------------
    // Cost Layers (FIFO / LIFO)
    // ------------------------------------------------------------------

    public function addCostLayer(
        string $tenantId,
        string $layerId,
        string $variantId,
        string $locationId,
        $quantity,
        int $unitCostCents,
        string $currency = 'USD',
        string $method = 'FIFO',
        ?string $sourceMovementId = null
    ): array {
        if ((float)$quantity <= 0) {
            throw new InvalidArgumentException('cost layer quantity must be > 0');
        }
        return $this->withTenantTx(
            $tenantId,
            function (PDO $pdo) use ($tenantId, $layerId, $variantId, $locationId, $quantity, $unitCostCents, $currency, $method, $sourceMovementId) {
                $stmt = $pdo->prepare(
                    "INSERT INTO {$this->tbl('cost_layers')} " .
                    "(tenant_id, id, variant_id, location_id, method, initial_quantity, remaining_quantity, unit_cost_cents, currency, source_movement_id) " .
                    "VALUES (:tenant_id, :id, :variant_id, :location_id, :method, :qty, :qty, :unit_cost_cents, :currency, :source_movement_id) " .
                    "RETURNING tenant_id, id, variant_id, location_id, method, initial_quantity::text, remaining_quantity::text, unit_cost_cents, currency, version"
                );
                $stmt->execute([
                    ':tenant_id' => $tenantId,
                    ':id' => $layerId,
                    ':variant_id' => $variantId,
                    ':location_id' => $locationId,
                    ':method' => strtoupper($method),
                    ':qty' => (string)$quantity,
                    ':unit_cost_cents' => $unitCostCents,
                    ':currency' => strtoupper($currency),
                    ':source_movement_id' => $sourceMovementId,
                ]);
                $r = $stmt->fetch(PDO::FETCH_ASSOC);
                return [
                    'tenantId' => (string)$r['tenant_id'],
                    'id' => (string)$r['id'],
                    'variantId' => (string)$r['variant_id'],
                    'locationId' => (string)$r['location_id'],
                    'method' => (string)$r['method'],
                    'initialQuantity' => (string)$r['initial_quantity'],
                    'remainingQuantity' => (string)$r['remaining_quantity'],
                    'unitCostCents' => (int)$r['unit_cost_cents'],
                    'currency' => (string)$r['currency'],
                    'version' => (int)$r['version'],
                ];
            }
        );
    }

    public function consumeCostLayers(
        string $tenantId,
        string $variantId,
        string $locationId,
        $quantity,
        string $method = 'FIFO'
    ): array {
        $need = (float)$quantity;
        if ($need <= 0) {
            throw new InvalidArgumentException('consume quantity must be > 0');
        }
        $orderDir = strtoupper($method) === 'LIFO' ? 'DESC' : 'ASC';
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $variantId, $locationId, $need, $orderDir, $quantity) {
            $stmt = $pdo->prepare(
                "SELECT id, remaining_quantity, unit_cost_cents " .
                "FROM {$this->tbl('cost_layers')} " .
                "WHERE tenant_id = :tenant_id AND variant_id = :variant_id AND location_id = :location_id AND remaining_quantity > 0 " .
                "ORDER BY received_at {$orderDir}, id {$orderDir} FOR UPDATE"
            );
            $stmt->execute([
                ':tenant_id' => $tenantId,
                ':variant_id' => $variantId,
                ':location_id' => $locationId,
            ]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $rem = $need;
            $totalCostCents = 0;
            $allocations = [];

            foreach ($rows as $r) {
                if ($rem <= 0) {
                    break;
                }
                $avail = (float)$r['remaining_quantity'];
                $take = min($avail, $rem);
                $newRem = $avail - $take;
                $upd = $pdo->prepare(
                    "UPDATE {$this->tbl('cost_layers')} SET remaining_quantity = :new_rem, version = version + 1 " .
                    "WHERE tenant_id = :tenant_id AND id = :id"
                );
                $upd->execute([
                    ':new_rem' => (string)$newRem,
                    ':tenant_id' => $tenantId,
                    ':id' => (string)$r['id'],
                ]);
                $unitCents = (int)$r['unit_cost_cents'];
                $totalCostCents += (int)round($take * $unitCents);
                $allocations[] = [
                    'layerId' => (string)$r['id'],
                    'quantity' => (string)$take,
                    'unitCostCents' => $unitCents,
                ];
                $rem -= $take;
            }

            if ($rem > 1e-9) {
                throw new InsufficientCostLayersException(
                    "Insufficient open cost layers for variant {$variantId} at {$locationId}"
                );
            }

            return [
                'consumedQuantity' => (string)$quantity,
                'totalCostCents' => $totalCostCents,
                'allocations' => $allocations,
            ];
        });
    }

    // ------------------------------------------------------------------
    // Lots, Serial Numbers & Kit Components
    // ------------------------------------------------------------------

    public function upsertLot(
        string $tenantId,
        string $lotId,
        string $variantId,
        string $locationId,
        string $lotNumber,
        $quantity,
        string $status = 'ACTIVE',
        ?string $manufacturedAt = null,
        ?string $expiresAt = null
    ): array {
        return $this->withTenantTx(
            $tenantId,
            function (PDO $pdo) use ($tenantId, $lotId, $variantId, $locationId, $lotNumber, $quantity, $status, $manufacturedAt, $expiresAt) {
                $stmt = $pdo->prepare(
                    "INSERT INTO {$this->tbl('lots')} " .
                    "(tenant_id, id, variant_id, location_id, lot_number, quantity, status, manufactured_at, expires_at) " .
                    "VALUES (:tenant_id, :id, :variant_id, :location_id, :lot_number, :quantity, :status, :mfg, :exp) " .
                    "ON CONFLICT (tenant_id, id) DO UPDATE SET quantity = EXCLUDED.quantity, status = EXCLUDED.status " .
                    "RETURNING tenant_id, id, variant_id, location_id, lot_number, quantity::text, status"
                );
                $stmt->execute([
                    ':tenant_id' => $tenantId,
                    ':id' => $lotId,
                    ':variant_id' => $variantId,
                    ':location_id' => $locationId,
                    ':lot_number' => $lotNumber,
                    ':quantity' => (string)$quantity,
                    ':status' => strtoupper($status),
                    ':mfg' => $manufacturedAt,
                    ':exp' => $expiresAt,
                ]);
                $r = $stmt->fetch(PDO::FETCH_ASSOC);
                return [
                    'tenantId' => (string)$r['tenant_id'],
                    'id' => (string)$r['id'],
                    'variantId' => (string)$r['variant_id'],
                    'locationId' => (string)$r['location_id'],
                    'lotNumber' => (string)$r['lot_number'],
                    'quantity' => (string)$r['quantity'],
                    'status' => (string)$r['status'],
                ];
            }
        );
    }

    public function registerSerial(
        string $tenantId,
        string $serialId,
        string $variantId,
        string $serialNumber,
        ?string $locationId = null,
        ?string $lotId = null,
        string $status = 'AVAILABLE',
        ?int $unitCostCents = null,
        ?string $currency = null
    ): array {
        return $this->withTenantTx(
            $tenantId,
            function (PDO $pdo) use ($tenantId, $serialId, $variantId, $serialNumber, $locationId, $lotId, $status, $unitCostCents, $currency) {
                $stmt = $pdo->prepare(
                    "INSERT INTO {$this->tbl('serial_numbers')} " .
                    "(tenant_id, id, variant_id, location_id, lot_id, serial_number, status, unit_cost_cents, currency) " .
                    "VALUES (:tenant_id, :id, :variant_id, :location_id, :lot_id, :serial_number, :status, :unit_cost_cents, :currency) " .
                    "RETURNING tenant_id, id, variant_id, location_id, lot_id, serial_number, status, unit_cost_cents, currency"
                );
                $stmt->execute([
                    ':tenant_id' => $tenantId,
                    ':id' => $serialId,
                    ':variant_id' => $variantId,
                    ':location_id' => $locationId,
                    ':lot_id' => $lotId,
                    ':serial_number' => $serialNumber,
                    ':status' => strtoupper($status),
                    ':unit_cost_cents' => $unitCostCents,
                    ':currency' => $currency !== null ? strtoupper($currency) : null,
                ]);
                $r = $stmt->fetch(PDO::FETCH_ASSOC);
                return [
                    'tenantId' => (string)$r['tenant_id'],
                    'id' => (string)$r['id'],
                    'variantId' => (string)$r['variant_id'],
                    'locationId' => isset($r['location_id']) ? (string)$r['location_id'] : null,
                    'lotId' => isset($r['lot_id']) ? (string)$r['lot_id'] : null,
                    'serialNumber' => (string)$r['serial_number'],
                    'status' => (string)$r['status'],
                    'unitCostCents' => isset($r['unit_cost_cents']) ? (int)$r['unit_cost_cents'] : null,
                    'currency' => isset($r['currency']) ? (string)$r['currency'] : null,
                ];
            }
        );
    }

    public function getSerialByNumber(string $tenantId, string $serialNumber): ?array
    {
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $serialNumber) {
            $stmt = $pdo->prepare(
                "SELECT tenant_id, id, variant_id, location_id, lot_id, serial_number, status, unit_cost_cents, currency " .
                "FROM {$this->tbl('serial_numbers')} WHERE tenant_id = :tenant_id AND serial_number = :serial_number"
            );
            $stmt->execute([':tenant_id' => $tenantId, ':serial_number' => $serialNumber]);
            $r = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($r === false) {
                return null;
            }
            return [
                'tenantId' => (string)$r['tenant_id'],
                'id' => (string)$r['id'],
                'variantId' => (string)$r['variant_id'],
                'locationId' => isset($r['location_id']) ? (string)$r['location_id'] : null,
                'lotId' => isset($r['lot_id']) ? (string)$r['lot_id'] : null,
                'serialNumber' => (string)$r['serial_number'],
                'status' => (string)$r['status'],
                'unitCostCents' => isset($r['unit_cost_cents']) ? (int)$r['unit_cost_cents'] : null,
                'currency' => isset($r['currency']) ? (string)$r['currency'] : null,
            ];
        });
    }

    public function setKitComponent(string $tenantId, string $kitVariantId, string $componentVariantId, $quantity): array
    {
        if ((float)$quantity <= 0) {
            throw new InvalidArgumentException('kit component quantity must be > 0');
        }
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $kitVariantId, $componentVariantId, $quantity) {
            $stmt = $pdo->prepare(
                "INSERT INTO {$this->tbl('kit_components')} " .
                "(tenant_id, kit_variant_id, component_variant_id, quantity) " .
                "VALUES (:tenant_id, :kit_id, :comp_id, :qty) " .
                "ON CONFLICT (tenant_id, kit_variant_id, component_variant_id) DO UPDATE SET quantity = EXCLUDED.quantity " .
                "RETURNING tenant_id, kit_variant_id, component_variant_id, quantity::text"
            );
            $stmt->execute([
                ':tenant_id' => $tenantId,
                ':kit_id' => $kitVariantId,
                ':comp_id' => $componentVariantId,
                ':qty' => (string)$quantity,
            ]);
            $r = $stmt->fetch(PDO::FETCH_ASSOC);
            return [
                'tenantId' => (string)$r['tenant_id'],
                'kitVariantId' => (string)$r['kit_variant_id'],
                'componentVariantId' => (string)$r['component_variant_id'],
                'quantity' => (string)$r['quantity'],
            ];
        });
    }

    public function listKitComponents(string $tenantId, string $kitVariantId): array
    {
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $kitVariantId) {
            $stmt = $pdo->prepare(
                "SELECT tenant_id, kit_variant_id, component_variant_id, quantity::text " .
                "FROM {$this->tbl('kit_components')} " .
                "WHERE tenant_id = :tenant_id AND kit_variant_id = :kit_id ORDER BY component_variant_id ASC"
            );
            $stmt->execute([':tenant_id' => $tenantId, ':kit_id' => $kitVariantId]);
            return array_map(
                static fn ($r) => [
                    'tenantId' => (string)$r['tenant_id'],
                    'kitVariantId' => (string)$r['kit_variant_id'],
                    'componentVariantId' => (string)$r['component_variant_id'],
                    'quantity' => (string)$r['quantity'],
                ],
                $stmt->fetchAll(PDO::FETCH_ASSOC)
            );
        });
    }

    // ------------------------------------------------------------------
    // Suppliers, Purchase Orders & Stock Transfers
    // ------------------------------------------------------------------

    public function upsertSupplier(
        string $tenantId,
        string $supplierId,
        string $code,
        string $name,
        ?string $email = null,
        string $currency = 'USD',
        bool $active = true
    ): array {
        $normEmail = ($email !== null && trim($email) !== '') ? strtolower(trim($email)) : null;
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $supplierId, $code, $name, $normEmail, $currency, $active) {
            $stmt = $pdo->prepare(
                "INSERT INTO {$this->tbl('suppliers')} (tenant_id, id, code, name, email, currency, active) " .
                "VALUES (:tenant_id, :id, :code, :name, :email, :currency, CAST(:active AS boolean)) " .
                "ON CONFLICT (tenant_id, id) DO UPDATE SET code = EXCLUDED.code, name = EXCLUDED.name, " .
                "email = EXCLUDED.email, currency = EXCLUDED.currency, active = EXCLUDED.active " .
                "RETURNING tenant_id, id, code, name, email, currency, active"
            );
            $stmt->execute([
                ':tenant_id' => $tenantId,
                ':id' => $supplierId,
                ':code' => $code,
                ':name' => $name,
                ':email' => $normEmail,
                ':currency' => strtoupper($currency),
                ':active' => $active ? 'true' : 'false',
            ]);
            $r = $stmt->fetch(PDO::FETCH_ASSOC);
            return [
                'tenantId' => (string)$r['tenant_id'],
                'id' => (string)$r['id'],
                'code' => (string)$r['code'],
                'name' => (string)$r['name'],
                'email' => isset($r['email']) ? (string)$r['email'] : null,
                'currency' => (string)$r['currency'],
                'active' => (bool)$r['active'],
            ];
        });
    }

    public function createPurchaseOrder(
        string $tenantId,
        string $poId,
        string $supplierId,
        string $locationId,
        string $poNumber,
        string $currency,
        array $lines,
        string $status = 'SUBMITTED'
    ): array {
        $st = strtoupper($status);
        $cur = strtoupper($currency);
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $poId, $supplierId, $locationId, $poNumber, $cur, $lines, $st) {
            $pdo->prepare(
                "INSERT INTO {$this->tbl('purchase_orders')} (tenant_id, id, supplier_id, location_id, po_number, status, currency) " .
                "VALUES (:tenant_id, :id, :supplier_id, :location_id, :po_number, :status, :currency)"
            )->execute([
                ':tenant_id' => $tenantId,
                ':id' => $poId,
                ':supplier_id' => $supplierId,
                ':location_id' => $locationId,
                ':po_number' => $poNumber,
                ':status' => $st,
                ':currency' => $cur,
            ]);
            $created = [];
            foreach ($lines as $ln) {
                $lid = (string)($ln['id'] ?? Uuid::uuid4()->toString());
                $vid = (string)($ln['variantId'] ?? $ln['variant_id']);
                $oqty = (string)($ln['orderedQuantity'] ?? $ln['ordered_quantity']);
                $ucents = (int)($ln['unitCostCents'] ?? $ln['unit_cost_cents'] ?? 0);
                $pdo->prepare(
                    "INSERT INTO {$this->tbl('purchase_order_lines')} " .
                    "(tenant_id, id, purchase_order_id, variant_id, ordered_quantity, received_quantity, unit_cost_cents) " .
                    "VALUES (:tenant_id, :id, :po_id, :variant_id, :oqty, 0, :ucents)"
                )->execute([
                    ':tenant_id' => $tenantId,
                    ':id' => $lid,
                    ':po_id' => $poId,
                    ':variant_id' => $vid,
                    ':oqty' => $oqty,
                    ':ucents' => $ucents,
                ]);
                $created[] = [
                    'id' => $lid,
                    'variantId' => $vid,
                    'orderedQuantity' => $oqty,
                    'receivedQuantity' => '0',
                    'unitCostCents' => $ucents,
                ];
            }
            return [
                'tenantId' => $tenantId,
                'id' => $poId,
                'supplierId' => $supplierId,
                'locationId' => $locationId,
                'poNumber' => $poNumber,
                'status' => $st,
                'currency' => $cur,
                'lines' => $created,
            ];
        });
    }

    public function receivePurchaseOrderLine(string $tenantId, string $poId, string $variantId, $receiveQuantity): array
    {
        if ((float)$receiveQuantity <= 0) {
            throw new InvalidArgumentException('receiveQuantity must be > 0');
        }
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $poId, $variantId, $receiveQuantity) {
            $upd = $pdo->prepare(
                "UPDATE {$this->tbl('purchase_order_lines')} SET received_quantity = received_quantity + :delta " .
                "WHERE tenant_id = :tenant_id AND purchase_order_id = :po_id AND variant_id = :variant_id"
            );
            $upd->execute([
                ':delta' => (string)$receiveQuantity,
                ':tenant_id' => $tenantId,
                ':po_id' => $poId,
                ':variant_id' => $variantId,
            ]);
            if ($upd->rowCount() === 0) {
                throw new ExtendedEntityNotFoundException("PO line not found: {$poId}/{$variantId}");
            }
            $linesStmt = $pdo->prepare(
                "SELECT id, variant_id, ordered_quantity::text, received_quantity::text, unit_cost_cents " .
                "FROM {$this->tbl('purchase_order_lines')} WHERE tenant_id = :tenant_id AND purchase_order_id = :po_id ORDER BY variant_id ASC"
            );
            $linesStmt->execute([':tenant_id' => $tenantId, ':po_id' => $poId]);
            $lrows = $linesStmt->fetchAll(PDO::FETCH_ASSOC);
            $allDone = true;
            foreach ($lrows as $lr) {
                if ((float)$lr['received_quantity'] < (float)$lr['ordered_quantity']) {
                    $allDone = false;
                    break;
                }
            }
            $newStatus = $allDone ? 'RECEIVED' : 'PARTIALLY_RECEIVED';
            $poStmt = $pdo->prepare(
                "UPDATE {$this->tbl('purchase_orders')} SET status = :status WHERE tenant_id = :tenant_id AND id = :po_id " .
                "RETURNING tenant_id, id, supplier_id, location_id, po_number, status, currency"
            );
            $poStmt->execute([':status' => $newStatus, ':tenant_id' => $tenantId, ':po_id' => $poId]);
            $p = $poStmt->fetch(PDO::FETCH_ASSOC);
            return [
                'tenantId' => (string)$p['tenant_id'],
                'id' => (string)$p['id'],
                'supplierId' => (string)$p['supplier_id'],
                'locationId' => (string)$p['location_id'],
                'poNumber' => (string)$p['po_number'],
                'status' => (string)$p['status'],
                'currency' => (string)$p['currency'],
                'lines' => array_map(
                    static fn ($r) => [
                        'id' => (string)$r['id'],
                        'variantId' => (string)$r['variant_id'],
                        'orderedQuantity' => (string)$r['ordered_quantity'],
                        'receivedQuantity' => (string)$r['received_quantity'],
                        'unitCostCents' => (int)$r['unit_cost_cents'],
                    ],
                    $lrows
                ),
            ];
        });
    }

    public function getPurchaseOrder(string $tenantId, string $poId): ?array
    {
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $poId) {
            $poStmt = $pdo->prepare(
                "SELECT tenant_id, id, supplier_id, location_id, po_number, status, currency " .
                "FROM {$this->tbl('purchase_orders')} WHERE tenant_id = :tenant_id AND id = :po_id"
            );
            $poStmt->execute([':tenant_id' => $tenantId, ':po_id' => $poId]);
            $p = $poStmt->fetch(PDO::FETCH_ASSOC);
            if ($p === false) {
                return null;
            }
            $linesStmt = $pdo->prepare(
                "SELECT id, variant_id, ordered_quantity::text, received_quantity::text, unit_cost_cents " .
                "FROM {$this->tbl('purchase_order_lines')} WHERE tenant_id = :tenant_id AND purchase_order_id = :po_id ORDER BY variant_id ASC"
            );
            $linesStmt->execute([':tenant_id' => $tenantId, ':po_id' => $poId]);
            return [
                'tenantId' => (string)$p['tenant_id'],
                'id' => (string)$p['id'],
                'supplierId' => (string)$p['supplier_id'],
                'locationId' => (string)$p['location_id'],
                'poNumber' => (string)$p['po_number'],
                'status' => (string)$p['status'],
                'currency' => (string)$p['currency'],
                'lines' => array_map(
                    static fn ($r) => [
                        'id' => (string)$r['id'],
                        'variantId' => (string)$r['variant_id'],
                        'orderedQuantity' => (string)$r['ordered_quantity'],
                        'receivedQuantity' => (string)$r['received_quantity'],
                        'unitCostCents' => (int)$r['unit_cost_cents'],
                    ],
                    $linesStmt->fetchAll(PDO::FETCH_ASSOC)
                ),
            ];
        });
    }

    public function createTransfer(
        string $tenantId,
        string $transferId,
        string $fromLocationId,
        string $toLocationId,
        array $lines,
        string $status = 'IN_TRANSIT'
    ): array {
        $st = strtoupper($status);
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $transferId, $fromLocationId, $toLocationId, $lines, $st) {
            $pdo->prepare(
                "INSERT INTO {$this->tbl('transfers')} (tenant_id, id, from_location_id, to_location_id, status, shipped_at) " .
                "VALUES (:tenant_id, :id, :from_loc, :to_loc, :status, CASE WHEN :status = 'IN_TRANSIT' THEN now() ELSE NULL END)"
            )->execute([
                ':tenant_id' => $tenantId,
                ':id' => $transferId,
                ':from_loc' => $fromLocationId,
                ':to_loc' => $toLocationId,
                ':status' => $st,
            ]);
            $created = [];
            foreach ($lines as $ln) {
                $lid = (string)($ln['id'] ?? Uuid::uuid4()->toString());
                $vid = (string)($ln['variantId'] ?? $ln['variant_id']);
                $qty = (string)$ln['quantity'];
                $pdo->prepare(
                    "INSERT INTO {$this->tbl('transfer_lines')} (tenant_id, id, transfer_id, variant_id, quantity, received_quantity) " .
                    "VALUES (:tenant_id, :id, :transfer_id, :variant_id, :qty, 0)"
                )->execute([
                    ':tenant_id' => $tenantId,
                    ':id' => $lid,
                    ':transfer_id' => $transferId,
                    ':variant_id' => $vid,
                    ':qty' => $qty,
                ]);
                $created[] = ['id' => $lid, 'variantId' => $vid, 'quantity' => $qty, 'receivedQuantity' => '0'];
            }
            return [
                'tenantId' => $tenantId,
                'id' => $transferId,
                'fromLocationId' => $fromLocationId,
                'toLocationId' => $toLocationId,
                'status' => $st,
                'lines' => $created,
            ];
        });
    }

    public function receiveTransferLine(string $tenantId, string $transferId, string $variantId, $receiveQuantity): array
    {
        if ((float)$receiveQuantity <= 0) {
            throw new InvalidArgumentException('receiveQuantity must be > 0');
        }
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $transferId, $variantId, $receiveQuantity) {
            $upd = $pdo->prepare(
                "UPDATE {$this->tbl('transfer_lines')} SET received_quantity = received_quantity + :delta " .
                "WHERE tenant_id = :tenant_id AND transfer_id = :transfer_id AND variant_id = :variant_id"
            );
            $upd->execute([
                ':delta' => (string)$receiveQuantity,
                ':tenant_id' => $tenantId,
                ':transfer_id' => $transferId,
                ':variant_id' => $variantId,
            ]);
            if ($upd->rowCount() === 0) {
                throw new ExtendedEntityNotFoundException("Transfer line not found: {$transferId}/{$variantId}");
            }
            $linesStmt = $pdo->prepare(
                "SELECT id, variant_id, quantity::text, received_quantity::text " .
                "FROM {$this->tbl('transfer_lines')} WHERE tenant_id = :tenant_id AND transfer_id = :transfer_id ORDER BY variant_id ASC"
            );
            $linesStmt->execute([':tenant_id' => $tenantId, ':transfer_id' => $transferId]);
            $lrows = $linesStmt->fetchAll(PDO::FETCH_ASSOC);
            $allDone = true;
            foreach ($lrows as $lr) {
                if ((float)$lr['received_quantity'] < (float)$lr['quantity']) {
                    $allDone = false;
                    break;
                }
            }
            if ($allDone) {
                $tStmt = $pdo->prepare(
                    "UPDATE {$this->tbl('transfers')} SET status = 'RECEIVED', received_at = now() " .
                    "WHERE tenant_id = :tenant_id AND id = :transfer_id " .
                    "RETURNING tenant_id, id, from_location_id, to_location_id, status"
                );
            } else {
                $tStmt = $pdo->prepare(
                    "SELECT tenant_id, id, from_location_id, to_location_id, status " .
                    "FROM {$this->tbl('transfers')} WHERE tenant_id = :tenant_id AND id = :transfer_id"
                );
            }
            $tStmt->execute([':tenant_id' => $tenantId, ':transfer_id' => $transferId]);
            $t = $tStmt->fetch(PDO::FETCH_ASSOC);
            return [
                'tenantId' => (string)$t['tenant_id'],
                'id' => (string)$t['id'],
                'fromLocationId' => (string)$t['from_location_id'],
                'toLocationId' => (string)$t['to_location_id'],
                'status' => (string)$t['status'],
                'lines' => array_map(
                    static fn ($r) => [
                        'id' => (string)$r['id'],
                        'variantId' => (string)$r['variant_id'],
                        'quantity' => (string)$r['quantity'],
                        'receivedQuantity' => (string)$r['received_quantity'],
                    ],
                    $lrows
                ),
            ];
        });
    }

    public function getTransfer(string $tenantId, string $transferId): ?array
    {
        return $this->withTenantTx($tenantId, function (PDO $pdo) use ($tenantId, $transferId) {
            $tStmt = $pdo->prepare(
                "SELECT tenant_id, id, from_location_id, to_location_id, status " .
                "FROM {$this->tbl('transfers')} WHERE tenant_id = :tenant_id AND id = :transfer_id"
            );
            $tStmt->execute([':tenant_id' => $tenantId, ':transfer_id' => $transferId]);
            $t = $tStmt->fetch(PDO::FETCH_ASSOC);
            if ($t === false) {
                return null;
            }
            $linesStmt = $pdo->prepare(
                "SELECT id, variant_id, quantity::text, received_quantity::text " .
                "FROM {$this->tbl('transfer_lines')} WHERE tenant_id = :tenant_id AND transfer_id = :transfer_id ORDER BY variant_id ASC"
            );
            $linesStmt->execute([':tenant_id' => $tenantId, ':transfer_id' => $transferId]);
            return [
                'tenantId' => (string)$t['tenant_id'],
                'id' => (string)$t['id'],
                'fromLocationId' => (string)$t['from_location_id'],
                'toLocationId' => (string)$t['to_location_id'],
                'status' => (string)$t['status'],
                'lines' => array_map(
                    static fn ($r) => [
                        'id' => (string)$r['id'],
                        'variantId' => (string)$r['variant_id'],
                        'quantity' => (string)$r['quantity'],
                        'receivedQuantity' => (string)$r['received_quantity'],
                    ],
                    $linesStmt->fetchAll(PDO::FETCH_ASSOC)
                ),
            ];
        });
    }
}
