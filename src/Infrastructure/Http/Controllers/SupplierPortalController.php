<?php

declare(strict_types=1);

namespace InventoryApp\Infrastructure\Http\Controllers;

use DateTimeImmutable;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use InventoryApp\Infrastructure\Http\Response;
use Ramsey\Uuid\Uuid;

class SupplierPortalController
{
    private function ensureTable(): void
    {
        if (!Capsule::schema()->hasTable('supplier_asns')) {
            Capsule::schema()->create('supplier_asns', function (Blueprint $table) {
                $table->string('id', 64)->primary();
                $table->string('tenant_id', 64)->index();
                $table->string('asn_number', 64);
                $table->string('supplier_id', 64)->index();
                $table->string('expected_delivery', 64);
                $table->string('actual_delivery', 64)->nullable();
                $table->integer('item_count')->default(0);
                $table->string('status', 32)->default('SUBMITTED');
                $table->string('created_at', 64);
            });
        }
    }

    public function submitASN(string $tenantId, array $input): Response
    {
        try {
            $supplierId = $input['supplierId'] ?? null;
            if (!is_string($supplierId) || trim($supplierId) === '') {
                return new Response(['error' => 'supplierId is required'], 400);
            }

            $this->ensureTable();
            $id = Uuid::uuid4()->toString();
            $asnNumber = isset($input['asnNumber']) && is_string($input['asnNumber']) && trim($input['asnNumber']) !== ''
                ? trim($input['asnNumber'])
                : 'ASN-' . strtoupper(substr($id, 0, 8));
            $expectedDelivery = $input['expectedDelivery'] ?? $input['expectedArrivalDate'] ?? (new DateTimeImmutable('+7 days'))->format(DATE_ATOM);

            $items = [];
            if (isset($input['lineItemsJson']) && is_string($input['lineItemsJson'])) {
                $items = json_decode($input['lineItemsJson'], true) ?: [];
            } elseif (isset($input['lines']) && is_array($input['lines'])) {
                $items = $input['lines'];
            }

            $createdAt = (new DateTimeImmutable())->format(DATE_ATOM);

            Capsule::table('supplier_asns')->insert([
                'id' => $id,
                'tenant_id' => $tenantId,
                'asn_number' => $asnNumber,
                'supplier_id' => $supplierId,
                'expected_delivery' => $expectedDelivery,
                'actual_delivery' => null,
                'item_count' => count($items),
                'status' => 'SUBMITTED',
                'created_at' => $createdAt,
            ]);

            return new Response([
                'success' => true,
                'id' => $id,
                'tenantId' => $tenantId,
                'asnNumber' => $asnNumber,
                'supplierId' => $supplierId,
                'expectedDelivery' => $expectedDelivery,
                'itemCount' => count($items),
                'status' => 'SUBMITTED',
                'createdAt' => $createdAt,
            ], 201);
        } catch (\Throwable $e) {
            return new Response(['error' => 'Failed to submit ASN'], 500);
        }
    }

    public function listASNs(string $tenantId, ?string $supplierId = null): Response
    {
        try {
            $this->ensureTable();
            $query = Capsule::table('supplier_asns')->where('tenant_id', $tenantId);
            if ($supplierId !== null && $supplierId !== '') {
                $query->where('supplier_id', $supplierId);
            }
            $rows = $query->orderBy('created_at', 'desc')->get();

            $result = [];
            foreach ($rows as $row) {
                $result[] = [
                    'id' => $row->id,
                    'tenantId' => $row->tenant_id,
                    'asnNumber' => $row->asn_number,
                    'supplierId' => $row->supplier_id,
                    'expectedDelivery' => $row->expected_delivery,
                    'actualDelivery' => $row->actual_delivery,
                    'itemCount' => (int)$row->item_count,
                    'status' => $row->status,
                    'createdAt' => $row->created_at,
                ];
            }

            return new Response($result, 200);
        } catch (\Throwable $e) {
            return new Response(['error' => 'Failed to list ASNs'], 500);
        }
    }

    public function deliverASN(string $tenantId, string $id): Response
    {
        try {
            $this->ensureTable();
            $existing = Capsule::table('supplier_asns')
                ->where('id', $id)
                ->where('tenant_id', $tenantId)
                ->first();
            if (!$existing) {
                return new Response(['error' => 'ASN not found'], 404);
            }

            $actualDelivery = (new DateTimeImmutable())->format(DATE_ATOM);
            Capsule::table('supplier_asns')
                ->where('id', $id)
                ->where('tenant_id', $tenantId)
                ->update([
                    'status' => 'DELIVERED',
                    'actual_delivery' => $actualDelivery,
                ]);

            return new Response([
                'id' => $id,
                'status' => 'DELIVERED',
                'actualDelivery' => $actualDelivery,
            ], 200);
        } catch (\Throwable $e) {
            return new Response(['error' => 'Failed to deliver ASN'], 500);
        }
    }
}
