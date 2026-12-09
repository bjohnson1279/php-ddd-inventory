<?php

declare(strict_types=1);

namespace InventoryApp\Infrastructure\Http\Controllers;

use DateTimeImmutable;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use InventoryApp\Infrastructure\Canonical\CanonicalCycleCountRepository;
use InventoryApp\Infrastructure\Canonical\CycleCountNotFoundException;
use InventoryApp\Infrastructure\Canonical\CycleCountStateException;
use InventoryApp\Infrastructure\ConformanceHelper;
use InventoryApp\Infrastructure\Http\Response;
use Ramsey\Uuid\Uuid;

/**
 * Cycle counts are always scoped to the authenticated tenant passed in by the router.
 * A tenantId in the request body is never used to choose where a count is written; a
 * body tenantId that differs from the authenticated tenant is rejected with 403.
 *
 * With a canonical repository (STORAGE_MODE=canonical) counts persist to the shared
 * inventory.cycle_counts tables under forced RLS; otherwise the legacy table is used.
 */
class CycleCountController
{
    public function __construct(private ?CanonicalCycleCountRepository $canonical = null)
    {
    }

    private function tenantMismatch(string $tenantId, array $input): ?Response
    {
        $claimed = $input['tenantId'] ?? $input['tenant_id'] ?? null;
        if ($claimed !== null && $claimed !== '' && $claimed !== $tenantId) {
            return new Response(['error' => 'Tenant ID mismatch'], 403);
        }
        return null;
    }

    private function ensureTable(): void
    {
        if (!Capsule::schema()->hasTable('cycle_count_records')) {
            Capsule::schema()->create('cycle_count_records', function (Blueprint $table) {
                $table->string('id', 64)->primary();
                $table->string('tenant_id', 64)->index();
                $table->string('name', 255);
                $table->string('status', 32)->default('PENDING');
                $table->string('abc_classification', 16)->default('A');
                $table->string('zone', 64)->nullable();
                $table->boolean('is_blind_count')->default(false);
                $table->string('created_at', 64);
            });
        }
    }

    public function list(string $tenantId): Response
    {
        try {
            if ($this->canonical !== null) {
                return new Response($this->canonical->list($tenantId), 200);
            }
            $this->ensureTable();
            $rows = Capsule::table('cycle_count_records')
                ->where('tenant_id', $tenantId)
                ->orderBy('created_at', 'desc')
                ->get();

            $result = [];
            foreach ($rows as $row) {
                $result[] = [
                    'id' => $row->id,
                    'tenantId' => $row->tenant_id,
                    'name' => $row->name,
                    'status' => $row->status,
                    'abcClass' => $row->abc_classification,
                    'zone' => $row->zone,
                    'isBlindCount' => (bool)$row->is_blind_count,
                    'createdAt' => $row->created_at,
                ];
            }

            return new Response($result, 200);
        } catch (\Throwable $e) {
            return new Response(['error' => 'Failed to list cycle counts'], 500);
        }
    }

    public function start(string $tenantId, array $input, ?string $userId = null): Response
    {
        if ($mismatch = $this->tenantMismatch($tenantId, $input)) {
            return $mismatch;
        }
        try {
            $id = Uuid::uuid4()->toString();
            $name = isset($input['name']) && is_string($input['name']) && trim($input['name']) !== ''
                ? trim($input['name'])
                : 'Cycle Count';
            $abcClass = isset($input['abcClass']) && is_string($input['abcClass']) ? $input['abcClass'] : 'A';
            $zone = isset($input['zone']) && is_string($input['zone']) ? $input['zone'] : null;
            $isBlind = (bool)($input['isBlindCount'] ?? false);

            if ($this->canonical !== null) {
                $locationId = isset($input['locationId']) && is_string($input['locationId']) && $input['locationId'] !== ''
                    ? $input['locationId']
                    : null;
                return new Response(
                    $this->canonical->start($tenantId, $id, $name, $abcClass, $zone, $isBlind, $locationId, $userId),
                    201
                );
            }

            $this->ensureTable();
            $createdAt = (new DateTimeImmutable())->format(DATE_ATOM);

            Capsule::table('cycle_count_records')->insert([
                'id' => $id,
                'tenant_id' => $tenantId,
                'name' => $name,
                'status' => 'PENDING',
                'abc_classification' => $abcClass,
                'zone' => $zone,
                'is_blind_count' => $isBlind,
                'created_at' => $createdAt,
            ]);

            return new Response([
                'id' => $id,
                'tenantId' => $tenantId,
                'name' => $name,
                'status' => 'PENDING',
                'abcClass' => $abcClass,
                'zone' => $zone,
                'isBlindCount' => $isBlind,
                'createdAt' => $createdAt,
            ], 201);
        } catch (\InvalidArgumentException $e) {
            return new Response(['error' => $e->getMessage()], 400);
        } catch (\Throwable $e) {
            return new Response(['error' => 'Failed to start cycle count'], 500);
        }
    }

    public function submit(string $tenantId, array $input): Response
    {
        if ($mismatch = $this->tenantMismatch($tenantId, $input)) {
            return $mismatch;
        }
        $id = $input['id'] ?? null;
        if (!is_string($id) || $id === '') {
            return new Response(['error' => 'id is required'], 400);
        }
        $lines = is_array($input['countedLines'] ?? null) ? $input['countedLines'] : [];

        if ($this->canonical !== null) {
            try {
                $result = $this->canonical->submit($tenantId, $id, $lines);
                return new Response([
                    'id' => $id,
                    'status' => $result['count']['status'],
                    'updatedSkus' => count($result['lines']),
                    'lines' => $result['lines'],
                ], 200);
            } catch (CycleCountNotFoundException $e) {
                return new Response(['error' => $e->getMessage()], 404);
            } catch (CycleCountStateException $e) {
                return new Response(['error' => $e->getMessage()], 409);
            } catch (\InvalidArgumentException $e) {
                return new Response(['error' => $e->getMessage()], 400);
            } catch (\Throwable $e) {
                return new Response(['error' => 'Failed to submit cycle count'], 500);
            }
        }

        try {
            $this->ensureTable();
            // Only a pending count owned by the caller's tenant may reconcile stock.
            $record = Capsule::table('cycle_count_records')
                ->where('id', $id)
                ->where('tenant_id', $tenantId)
                ->first();
            if (!$record) {
                return new Response(['error' => 'Cycle count not found'], 404);
            }
            if ($record->status !== 'PENDING') {
                return new Response(['error' => "Cycle count is {$record->status}, not PENDING"], 409);
            }
            $updatedSkus = 0;

            foreach ($lines as $line) {
                $sku = $line['sku'] ?? '';
                $counted = isset($line['countedQuantity']) ? (int)$line['countedQuantity'] : null;
                $loc = $line['locationId'] ?? 'default';
                if ($sku !== '' && $counted !== null) {
                    try {
                        if (Capsule::schema()->hasTable('products') && Capsule::schema()->hasTable('product_locations')) {
                            $prod = Capsule::table('products')
                                ->where('sku', $sku)
                                ->where('tenant_id', $tenantId)
                                ->first();
                            if ($prod) {
                                Capsule::table('product_locations')
                                    ->where('product_id', $prod->id)
                                    ->where('location_id', $loc)
                                    ->update(['stock_quantity' => $counted]);
                                $updatedSkus++;
                                if (class_exists(ConformanceHelper::class)) {
                                    ConformanceHelper::invalidateCache($tenantId, $sku);
                                    ConformanceHelper::bumpVersion($tenantId, $sku, $loc);
                                }
                            }
                        }
                    } catch (\Throwable $e) {
                        // Best-effort stock update
                    }
                }
            }

            Capsule::table('cycle_count_records')
                ->where('id', $id)
                ->where('tenant_id', $tenantId)
                ->update(['status' => 'COMPLETED']);

            return new Response([
                'id' => $id,
                'status' => 'COMPLETED',
                'updatedSkus' => $updatedSkus,
            ], 200);
        } catch (\Throwable $e) {
            return new Response(['error' => 'Failed to submit cycle count'], 500);
        }
    }
}
