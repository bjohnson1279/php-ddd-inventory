<?php

declare(strict_types=1);

namespace InventoryApp\Infrastructure\Http\Controllers;

use InventoryApp\Domain\CRDT\CRDTStockResolver;
use InventoryApp\Infrastructure\Http\RequestInterface;
use InventoryApp\Infrastructure\Http\Response;
use InventoryApp\Infrastructure\Models\CrdtReplicaStateModel;

class CrdtReplicationController
{
    private function compositeId(string $tenantId, string $sku, string $locationId): string
    {
        return "{$tenantId}::{$sku}::{$locationId}";
    }

    private function toDto(CrdtReplicaStateModel $model): array
    {
        $increments = is_array($model->increments) ? $model->increments : [];
        $decrements = is_array($model->decrements) ? $model->decrements : [];
        return [
            'tenantId' => $model->tenant_id,
            'sku' => $model->sku,
            'locationId' => $model->location_id,
            'increments' => $increments,
            'decrements' => $decrements,
            'value' => CRDTStockResolver::calculateValue([
                'sku' => $model->sku,
                'increments' => $increments,
                'decrements' => $decrements,
            ]),
            'version' => (int) $model->version,
            'updatedAt' => $model->updated_at,
        ];
    }

    private function getOrCreate(string $tenantId, string $sku, string $locationId): CrdtReplicaStateModel
    {
        $id = $this->compositeId($tenantId, $sku, $locationId);
        $model = CrdtReplicaStateModel::where('tenant_id', $tenantId)
            ->where('sku', $sku)
            ->where('location_id', $locationId)
            ->first();

        if ($model !== null) {
            return $model;
        }

        $model = new CrdtReplicaStateModel([
            'id' => $id,
            'tenant_id' => $tenantId,
            'sku' => $sku,
            'location_id' => $locationId,
            'increments' => [],
            'decrements' => [],
            'version' => 0,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
        return $model;
    }

    public function increment(RequestInterface $request, string $tenantId): Response
    {
        $data = $request->validate([
            'sku' => 'required|string',
            'locationId' => 'required|string',
            'regionId' => 'required|string',
            'amount' => 'required|integer',
        ]);
        $amount = (int) ($data['amount'] ?? 0);
        if ($amount <= 0) {
            return new Response(['error' => 'amount must be positive'], 400);
        }

        $model = $this->getOrCreate($tenantId, (string) $data['sku'], (string) $data['locationId']);
        $increments = is_array($model->increments) ? $model->increments : [];
        $region = (string) $data['regionId'];
        $increments[$region] = (int) ($increments[$region] ?? 0) + $amount;

        $model->increments = $increments;
        $model->version = ((int) $model->version) + 1;
        $model->updated_at = date('Y-m-d H:i:s');
        $model->save();

        return new Response($this->toDto($model), 200);
    }

    public function decrement(RequestInterface $request, string $tenantId): Response
    {
        $data = $request->validate([
            'sku' => 'required|string',
            'locationId' => 'required|string',
            'regionId' => 'required|string',
            'amount' => 'required|integer',
        ]);
        $amount = (int) ($data['amount'] ?? 0);
        if ($amount <= 0) {
            return new Response(['error' => 'amount must be positive'], 400);
        }

        $model = $this->getOrCreate($tenantId, (string) $data['sku'], (string) $data['locationId']);
        $decrements = is_array($model->decrements) ? $model->decrements : [];
        $region = (string) $data['regionId'];
        $decrements[$region] = (int) ($decrements[$region] ?? 0) + $amount;

        $model->decrements = $decrements;
        $model->version = ((int) $model->version) + 1;
        $model->updated_at = date('Y-m-d H:i:s');
        $model->save();

        return new Response($this->toDto($model), 200);
    }

    public function merge(RequestInterface $request, string $tenantId): Response
    {
        $data = $request->validate([
            'sku' => 'required|string',
            'locationId' => 'required|string',
            'increments' => 'nullable|array',
            'decrements' => 'nullable|array',
        ]);
        $inc = is_array($data['increments'] ?? null) ? $data['increments'] : [];
        $dec = is_array($data['decrements'] ?? null) ? $data['decrements'] : [];

        foreach ([$inc, $dec] as $map) {
            foreach ($map as $region => $val) {
                if (!is_numeric($val) || (int) $val < 0) {
                    return new Response(['error' => "Negative counter value for region {$region}"], 400);
                }
            }
        }

        $sku = (string) $data['sku'];
        $locationId = (string) $data['locationId'];
        $model = $this->getOrCreate($tenantId, $sku, $locationId);

        $merged = CRDTStockResolver::mergeCounters(
            [
                'sku' => $sku,
                'increments' => is_array($model->increments) ? $model->increments : [],
                'decrements' => is_array($model->decrements) ? $model->decrements : [],
            ],
            [
                'sku' => $sku,
                'increments' => $inc,
                'decrements' => $dec,
            ]
        );

        $model->increments = $merged['increments'];
        $model->decrements = $merged['decrements'];
        $model->version = ((int) $model->version) + 1;
        $model->updated_at = date('Y-m-d H:i:s');
        $model->save();

        return new Response($this->toDto($model), 200);
    }

    public function listStates(RequestInterface $request, string $tenantId): Response
    {
        $rows = CrdtReplicaStateModel::where('tenant_id', $tenantId)
            ->orderBy('sku')
            ->orderBy('location_id')
            ->get();
        $states = [];
        foreach ($rows as $row) {
            $states[] = $this->toDto($row);
        }
        return new Response(['states' => $states], 200);
    }

    public function getState(RequestInterface $request, string $tenantId, string $sku, string $locationId): Response
    {
        $model = CrdtReplicaStateModel::where('tenant_id', $tenantId)
            ->where('sku', $sku)
            ->where('location_id', $locationId)
            ->first();
        if ($model === null) {
            return new Response(['error' => 'CRDT replica state not found'], 404);
        }
        return new Response($this->toDto($model), 200);
    }
}
