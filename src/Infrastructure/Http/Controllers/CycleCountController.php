<?php

declare(strict_types=1);

namespace InventoryApp\Infrastructure\Http\Controllers;

use DateTimeImmutable;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use InventoryApp\Infrastructure\ConformanceHelper;
use InventoryApp\Infrastructure\Http\Response;
use Ramsey\Uuid\Uuid;

class CycleCountController
{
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

    public function start(string $tenantId, array $input): Response
    {
        try {
            $this->ensureTable();
            $id = Uuid::uuid4()->toString();
            $effectiveTenant = isset($input['tenantId']) && is_string($input['tenantId']) && $input['tenantId'] !== ''
                ? $input['tenantId']
                : $tenantId;
            $name = isset($input['name']) && is_string($input['name']) && trim($input['name']) !== ''
                ? trim($input['name'])
                : 'Cycle Count';
            $abcClass = isset($input['abcClass']) && is_string($input['abcClass']) ? $input['abcClass'] : 'A';
            $zone = isset($input['zone']) && is_string($input['zone']) ? $input['zone'] : null;
            $isBlind = (bool)($input['isBlindCount'] ?? false);
            $createdAt = (new DateTimeImmutable())->format(DATE_ATOM);

            Capsule::table('cycle_count_records')->insert([
                'id' => $id,
                'tenant_id' => $effectiveTenant,
                'name' => $name,
                'status' => 'PENDING',
                'abc_classification' => $abcClass,
                'zone' => $zone,
                'is_blind_count' => $isBlind,
                'created_at' => $createdAt,
            ]);

            return new Response([
                'id' => $id,
                'tenantId' => $effectiveTenant,
                'name' => $name,
                'status' => 'PENDING',
                'abcClass' => $abcClass,
                'zone' => $zone,
                'isBlindCount' => $isBlind,
                'createdAt' => $createdAt,
            ], 201);
        } catch (\Throwable $e) {
            return new Response(['error' => 'Failed to start cycle count'], 500);
        }
    }

    public function submit(string $tenantId, array $input): Response
    {
        try {
            $this->ensureTable();
            $lines = is_array($input['countedLines'] ?? null) ? $input['countedLines'] : [];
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
                                ->whereIn('tenant_id', [$tenantId, 'system'])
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

            $id = $input['id'] ?? null;
            if (is_string($id) && $id !== '') {
                Capsule::table('cycle_count_records')
                    ->where('id', $id)
                    ->where('tenant_id', $tenantId)
                    ->update(['status' => 'COMPLETED']);
            }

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
