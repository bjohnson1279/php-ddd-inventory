<?php

declare(strict_types=1);

namespace InventoryApp\Infrastructure\Http\Controllers;

use InventoryApp\Application\Autonomous\AutonomousInventoryEngine;
use InventoryApp\Infrastructure\Http\RequestInterface;
use InventoryApp\Infrastructure\Http\Response;
use InventoryApp\Infrastructure\Models\AutonomousExecutionLogModel;
use Ramsey\Uuid\Uuid;

class AutonomousController
{
    private const VALID_MODES = ['HUMAN_IN_THE_LOOP', 'FULLY_AUTONOMOUS'];
    private const VALID_STATUSES = ['PENDING_APPROVAL', 'EXECUTED', 'REJECTED'];

    private function toDto(AutonomousExecutionLogModel $row): array
    {
        return [
            'id' => $row->id,
            'tenantId' => $row->tenant_id,
            'sku' => $row->sku,
            'action' => $row->action,
            'quantity' => (int) $row->quantity,
            'mode' => $row->mode,
            'status' => $row->status,
            'triggerSource' => $row->trigger_source,
            'createdAt' => $row->created_at,
            'decidedAt' => $row->decided_at,
        ];
    }

    public function runCycle(
        string $tenantId,
        array $items,
        string $mode = 'HUMAN_IN_THE_LOOP',
        string $triggerSource = 'MANUAL'
    ): array {
        $normalizedMode = strtoupper(trim($mode));
        if (!in_array($normalizedMode, self::VALID_MODES, true)) {
            throw new \InvalidArgumentException("Unsupported autonomous mode: {$mode}");
        }

        $normalizedItems = [];
        foreach ($items as $item) {
            $normalizedItems[] = [
                'sku' => $item['sku'] ?? 'UNKNOWN',
                'current_stock' => (int) ($item['current_stock'] ?? $item['stock'] ?? 0),
                'reorder_point' => (int) ($item['reorder_point'] ?? $item['minStock'] ?? 10),
            ];
        }

        $engine = new AutonomousInventoryEngine($normalizedMode);
        $actions = $engine->evaluateStockLevels($normalizedItems);

        $now = date('Y-m-d H:i:s');
        $logs = [];
        foreach ($actions as $act) {
            $status = $normalizedMode === 'FULLY_AUTONOMOUS' ? 'EXECUTED' : 'PENDING_APPROVAL';
            $row = AutonomousExecutionLogModel::create([
                'id' => 'auto-' . substr(str_replace('-', '', Uuid::uuid4()->toString()), 0, 12),
                'tenant_id' => $tenantId,
                'sku' => (string) $act['sku'],
                'action' => (string) $act['action'],
                'quantity' => max(1, (int) $act['order_quantity']),
                'mode' => $normalizedMode,
                'status' => $status,
                'trigger_source' => $triggerSource,
                'created_at' => $now,
                'decided_at' => $status === 'EXECUTED' ? $now : null,
            ]);
            $logs[] = $this->toDto($row);
        }

        return $logs;
    }

    public function run(RequestInterface $request, string $tenantId): Response
    {
        $data = $request->validate([
            'mode' => 'nullable|string',
            'items' => 'required|array',
        ]);
        $mode = isset($data['mode']) ? (string) $data['mode'] : 'HUMAN_IN_THE_LOOP';
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];

        try {
            $logs = $this->runCycle($tenantId, $items, $mode, 'MANUAL');
            return new Response(['runCount' => count($logs), 'logs' => $logs], 200);
        } catch (\InvalidArgumentException $e) {
            return new Response(['error' => $e->getMessage()], 400);
        }
    }

    public function listLogs(RequestInterface $request, string $tenantId): Response
    {
        $status = $request->query('status');
        $query = AutonomousExecutionLogModel::where('tenant_id', $tenantId)
            ->orderBy('created_at', 'desc');

        if ($status !== null && trim((string) $status) !== '') {
            $normalized = strtoupper(trim((string) $status));
            if (!in_array($normalized, self::VALID_STATUSES, true)) {
                return new Response(['error' => "Unsupported status: {$status}"], 400);
            }
            $query->where('status', $normalized);
        }

        $logs = [];
        foreach ($query->get() as $row) {
            $logs[] = $this->toDto($row);
        }
        return new Response(['logs' => $logs], 200);
    }

    public function approve(RequestInterface $request, string $tenantId, string $id): Response
    {
        $row = AutonomousExecutionLogModel::where('tenant_id', $tenantId)
            ->where('id', $id)
            ->first();
        if ($row === null) {
            return new Response(['error' => 'Autonomous execution log not found'], 404);
        }
        if ($row->status !== 'PENDING_APPROVAL') {
            return new Response(['error' => "Log is already {$row->status}"], 409);
        }
        $row->status = 'EXECUTED';
        $row->decided_at = date('Y-m-d H:i:s');
        $row->save();
        return new Response($this->toDto($row), 200);
    }

    public function reject(RequestInterface $request, string $tenantId, string $id): Response
    {
        $row = AutonomousExecutionLogModel::where('tenant_id', $tenantId)
            ->where('id', $id)
            ->first();
        if ($row === null) {
            return new Response(['error' => 'Autonomous execution log not found'], 404);
        }
        if ($row->status !== 'PENDING_APPROVAL') {
            return new Response(['error' => "Log is already {$row->status}"], 409);
        }
        $row->status = 'REJECTED';
        $row->decided_at = date('Y-m-d H:i:s');
        $row->save();
        return new Response($this->toDto($row), 200);
    }
}
