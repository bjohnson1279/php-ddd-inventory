<?php

declare(strict_types=1);

namespace InventoryApp\Infrastructure\Http\Controllers;

use DateTimeImmutable;
use InventoryApp\Infrastructure\Http\Response;

class SidecarIntelligenceController
{
    /** @var callable|null */
    private $httpClient;

    public function __construct(?callable $httpClient = null)
    {
        $this->httpClient = $httpClient;
    }

    private function sidecarBaseUrl(): string
    {
        $raw = getenv('PYTHON_SIDECAR_URL') ?: 'http://localhost:5005';
        $trimmed = preg_replace('#/optimize/?$#', '', $raw);
        return rtrim((string)$trimmed, '/');
    }

    private function callSidecar(string $method, string $path, ?array $payload = null): ?array
    {
        $url = $this->sidecarBaseUrl() . $path;
        $headers = ['Content-Type: application/json'];
        $apiKey = getenv('INVENTORY_API_KEY') ?: getenv('SIDECAR_API_KEY');
        if ($apiKey !== false && $apiKey !== '') {
            $headers[] = 'X-API-Key: ' . $apiKey;
        }

        if ($this->httpClient !== null) {
            try {
                $res = ($this->httpClient)($method, $url, $payload, $headers);
                return is_array($res) ? $res : null;
            } catch (\Throwable $e) {
                return null;
            }
        }

        $opts = [
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers) . "\r\n",
                'timeout' => 3.0,
                'ignore_errors' => false,
            ],
        ];
        if ($payload !== null) {
            $opts['http']['content'] = json_encode($payload);
        }
        $ctx = stream_context_create($opts);
        $raw = @file_get_contents($url, false, $ctx);
        if ($raw === false) {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    public function simulateDigitalTwin(array $input): Response
    {
        $waves = max(1, (int)($input['orderWaveCount'] ?? 10));
        $pickers = max(1, (int)($input['activePickersCount'] ?? 5));
        $warehouseId = $input['warehouseId'] ?? 'WH-1';

        $proxied = $this->callSidecar('POST', '/simulate-warehouse', [
            'warehouse_id' => $warehouseId,
            'order_wave_count' => $waves,
            'active_pickers_count' => $pickers,
        ]);
        if ($proxied !== null) {
            return new Response($proxied, 200);
        }

        $totalOrders = $waves * 25;
        return new Response([
            'scenarioId' => 'SIM-' . random_int(1000, 9999),
            'durationSeconds' => 3600,
            'totalOrdersProcessed' => $totalOrders,
            'averageFulfillmentTimeMinutes' => round(12.5 / ($pickers / 5), 1),
            'bottleneckBinId' => 'BIN-B-104',
            'throughputPerHour' => round($totalOrders / 2, 1),
            'pickerUtilizationRate' => 0.88,
            'congestionHotspots' => ['Aisle 2 - High Velocity Rack', 'Dispatch Dock B'],
            'source' => 'local_fallback',
        ], 200);
    }

    public function queryCopilot(string $tenantId, array $input): Response
    {
        $query = $input['query'] ?? 'What is the stockout risk?';
        $proxied = $this->callSidecar('POST', '/copilot/query', [
            'query' => $query,
            'tenant_id' => $tenantId,
        ]);
        if ($proxied !== null) {
            return new Response($proxied, 200);
        }

        return new Response([
            'query' => $query,
            'intent' => 'INVENTORY_METRICS_QUERY',
            'insights' => "Analysis for \"{$query}\": Stock levels are optimal across primary fulfillment nodes. Reorder risk is low.",
            'metricData' => ['activeSkus' => 1450, 'totalStockOnHand' => 48900, 'stockoutRiskPercent' => 1.2],
            'suggestedActions' => ['Trigger replenishment for SKU-1002', 'Audit Bin B-104 for velocity bottleneck'],
            'source' => 'local_fallback',
        ], 200);
    }

    public function emissionsReport(string $tenantId): Response
    {
        $proxied = $this->callSidecar('GET', '/calculate-emissions?tenant_id=' . rawurlencode($tenantId));
        if ($proxied !== null) {
            return new Response($proxied, 200);
        }

        return new Response([
            'tenantId' => $tenantId,
            'period' => '2026-Q3',
            'transportEmissionsCo2eKg' => 12450.80,
            'facilityEmissionsCo2eKg' => 3820.40,
            'totalEmissionsCo2eKg' => 16271.20,
            'emissionsIntensityPerOrder' => 2.34,
            'breakdownByMode' => ['air' => 5800.0, 'groundExpress' => 4200.0, 'ltl' => 2450.80],
            'generatedAt' => (new DateTimeImmutable())->format(DATE_ATOM),
            'source' => 'local_fallback',
        ], 200);
    }
}
