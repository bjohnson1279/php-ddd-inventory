<?php

declare(strict_types=1);

namespace InventoryApp\Infrastructure\Http\Controllers;

use App\Domain\Aging\DeadStockRecommendationEngine;
use App\Domain\Aging\EsgEmissionsCalculator;
use App\Domain\Aging\InventoryAgingService;
use App\Domain\Billing\ApiUsageRecord;
use App\Domain\Billing\BillingHookService;
use App\Domain\Billing\TenantBillingTier;
use App\Domain\Billing\TierName;
use App\Domain\Intercompany\ConsolidationReportService;
use App\Domain\Intercompany\IntercompanyAccountingService;
use App\Domain\Intercompany\IntercompanyTransfer;
use App\Domain\Intercompany\TransferStatus;
use App\Domain\Labor\OperatorPerformanceService;
use App\Domain\Labor\PredictiveSchedulingEngine;
use App\Domain\YieldManagement\DynamicPricingEngine;
use App\Domain\YieldManagement\InventoryYieldMetrics;
use App\Domain\YieldManagement\LiquidationProfile;
use App\Domain\YieldManagement\YieldCalculationService;
use DateTimeImmutable;
use Illuminate\Database\Capsule\Manager as Capsule;
use InventoryApp\Infrastructure\Http\Response;

class Phase15To19Controller
{
    public function analyzeAging(string $tenantId, array $input): Response
    {
        $sku = $input['sku'] ?? 'SKU-DEFAULT';
        $locationId = $input['locationId'] ?? 'default';
        $now = new DateTimeImmutable();

        $entries = is_array($input['entries'] ?? null) ? $input['entries'] : [];
        $currentQuantity = isset($input['currentQuantity']) ? (int)$input['currentQuantity'] : 50;
        $unitCostCents = isset($input['unitCostCents']) ? (int)$input['unitCostCents'] : 1000;

        if (empty($entries)) {
            try {
                $layerTable = Capsule::schema()->hasTable('inventory_cost_layers')
                    ? 'inventory_cost_layers'
                    : (Capsule::schema()->hasTable('cost_layers') ? 'cost_layers' : null);
                if ($layerTable !== null) {
                    $layers = Capsule::table($layerTable)
                        ->where('tenant_id', $tenantId)
                        ->where('remaining_quantity', '>', 0)
                        ->get();
                    if (count($layers) > 0) {
                        $currentQuantity = 0;
                        $totalCost = 0;
                        foreach ($layers as $layer) {
                            $qty = (int)($layer->remaining_quantity ?? 0);
                            $cost = (int)($layer->unit_cost_cents ?? 0);
                            $currentQuantity += $qty;
                            $totalCost += $qty * $cost;
                            $entries[] = [
                                'quantity' => $qty,
                                'occurred_at' => $layer->received_at ?? $layer->created_at ?? $now->format(DATE_ATOM),
                            ];
                        }
                        $unitCostCents = $currentQuantity > 0 ? (int)round($totalCost / $currentQuantity) : 0;
                    }
                }
            } catch (\Throwable $e) {
                // Fall back to default aging entry
            }
        }

        if (empty($entries)) {
            $entries = [
                ['quantity' => $currentQuantity, 'occurred_at' => $now->modify('-200 days')->format(DATE_ATOM)],
            ];
        }

        $agingService = new InventoryAgingService();
        $engine = new DeadStockRecommendationEngine();
        $esgCalc = new EsgEmissionsCalculator();

        $aging = $agingService->calculateAgingBuckets($sku, $locationId, $tenantId, $now, $entries);
        $analysis = $engine->analyze(
            $sku,
            $locationId,
            $tenantId,
            $currentQuantity,
            $unitCostCents,
            $aging['daysSinceLastMovement'],
            $aging['bucket'],
            $currentQuantity > 20
        );
        $emissions = $esgCalc->calculateScrapEmissions($sku, $currentQuantity, 1.2);

        return new Response([
            'sku' => $analysis->sku,
            'locationId' => $analysis->locationId,
            'tenantId' => $analysis->tenantId,
            'currentQuantity' => $analysis->currentQuantity,
            'daysSinceLastMovement' => $analysis->daysSinceLastMovement,
            'isDeadStock' => $analysis->isDeadStock,
            'agingBucket' => $analysis->agingBucket,
            'lockedCapitalCents' => $analysis->lockedCapitalCents,
            'recommendedAction' => $analysis->recommendedAction,
            'potentialScrapEmissionsKg' => $emissions,
        ], 200);
    }

    public function consolidatedIntercompany(string $tenantId, array $input): Response
    {
        $acctService = new IntercompanyAccountingService();
        $consolidationService = new ConsolidationReportService();

        $rawTransfers = is_array($input['transfers'] ?? null) && count($input['transfers']) > 0
            ? $input['transfers']
            : [[
                'id' => 'TR-1',
                'sourceEntityId' => 'E1',
                'destinationEntityId' => 'E2',
                'sku' => 'SKU-1',
                'quantity' => 10,
                'transferPriceCents' => 1100,
                'baseUnitCostCents' => 1000,
                'tariffsCents' => 500,
            ]];

        $allEntries = [];
        foreach ($rawTransfers as $idx => $tr) {
            $transfer = new IntercompanyTransfer(
                (string)($tr['id'] ?? ('TR-' . ($idx + 1))),
                $tenantId,
                (string)($tr['sourceEntityId'] ?? 'E1'),
                (string)($tr['destinationEntityId'] ?? 'E2'),
                (string)($tr['sku'] ?? 'SKU-1'),
                (int)($tr['quantity'] ?? 1),
                (int)($tr['transferPriceCents'] ?? 1100),
                TransferStatus::DRAFT,
                (int)($tr['tariffsCents'] ?? 0)
            );
            $transfer->ship();
            $allEntries = array_merge(
                $allEntries,
                $acctService->generateEntriesForShipment($transfer, (int)($tr['baseUnitCostCents'] ?? 1000))
            );
            $transfer->receive();
            $allEntries = array_merge($allEntries, $acctService->generateEntriesForReceipt($transfer));
        }

        $netRevenueCents = $consolidationService->generateConsolidatedLedger($tenantId, $allEntries);

        return new Response([
            'tenantId' => $tenantId,
            'transferCount' => count($rawTransfers),
            'journalEntryCount' => count($allEntries),
            'consolidatedRevenueCents' => $netRevenueCents,
        ], 200);
    }

    public function evaluateBillingOverages(string $tenantId, array $input): Response
    {
        $record = new ApiUsageRecord(
            $tenantId,
            (string)($input['billingCycleId'] ?? date('Y-m')),
            (int)($input['apiRequestsCount'] ?? 0),
            (int)($input['storageBytesUsed'] ?? 0),
            (int)($input['activeSkusCount'] ?? 0)
        );
        $tier = new TenantBillingTier(
            (string)($input['tierName'] ?? TierName::PRO),
            (int)($input['maxRequestsPerMinute'] ?? 600),
            (int)($input['maxActiveSkus'] ?? 10000),
            (int)($input['includedApiRequestsPerMonth'] ?? 100000),
            (int)($input['baseMonthlyPriceCents'] ?? 9900)
        );

        $service = new BillingHookService();
        $events = $service->evaluateOverages($record, $tier);

        $serialized = array_map(static fn ($ev) => [
            'eventId' => $ev->eventId,
            'tenantId' => $ev->tenantId,
            'eventType' => $ev->eventType,
            'quantity' => $ev->quantity,
            'occurredAt' => $ev->occurredAt->format(DATE_ATOM),
        ], $events);

        return new Response([
            'tenantId' => $tenantId,
            'tierName' => $tier->tierName,
            'overageCount' => count($serialized),
            'events' => $serialized,
        ], 200);
    }

    public function recommendMarkdown(array $input): Response
    {
        $m = $input['metrics'] ?? null;
        $p = $input['profile'] ?? null;
        if (!is_array($m) || !is_array($p) || empty($m['sku']) || empty($p['sku'])) {
            return new Response(['error' => 'metrics and profile with sku are required'], 400);
        }

        $metrics = new InventoryYieldMetrics(
            (string)$m['sku'],
            (int)($m['daysInInventory'] ?? 0),
            isset($m['daysUntilExpiration']) && $m['daysUntilExpiration'] !== null ? (int)$m['daysUntilExpiration'] : null,
            (float)($m['historicalDailyDemand'] ?? 0.0),
            (int)($m['currentStockQuantity'] ?? 0)
        );
        $profile = new LiquidationProfile(
            (string)$p['sku'],
            (int)($p['basePriceCents'] ?? 0),
            (int)($p['holdingCostPerDayCents'] ?? 0),
            (int)($p['minFloorPriceCents'] ?? 0)
        );

        $engine = new DynamicPricingEngine(new YieldCalculationService());
        $rec = $engine->generateMarkdown($metrics, $profile);

        if ($rec === null) {
            return new Response(['recommendation' => null], 200);
        }

        return new Response([
            'recommendation' => [
                'id' => $rec->id,
                'sku' => $rec->sku,
                'recommendedPriceCents' => $rec->recommendedPriceCents,
                'reasoning' => $rec->reasoning,
                'status' => $rec->status,
            ],
        ], 200);
    }

    public function calculateLaborKpi(array $input): Response
    {
        $operatorId = $input['operatorId'] ?? null;
        if (!is_string($operatorId) || trim($operatorId) === '') {
            return new Response(['error' => 'operatorId is required'], 400);
        }

        try {
            $date = isset($input['targetDate']) ? new DateTimeImmutable((string)$input['targetDate']) : new DateTimeImmutable();
        } catch (\Throwable $e) {
            return new Response(['error' => 'Invalid targetDate'], 400);
        }

        $service = new OperatorPerformanceService();
        $kpi = $service->calculateDailyKpi(
            $operatorId,
            $date,
            (int)($input['totalPicks'] ?? 0),
            (float)($input['hoursWorked'] ?? 0.0),
            (int)($input['accurateCounts'] ?? 0),
            (int)($input['totalCounts'] ?? 0),
            (float)($input['distanceMeters'] ?? 0.0)
        );

        return new Response([
            'operatorId' => $kpi->operatorId,
            'targetDate' => $kpi->targetDate->format(DATE_ATOM),
            'actualPicksPerHour' => $kpi->actualPicksPerHour,
            'cycleCountAccuracyPercent' => $kpi->cycleCountAccuracyPercent,
            'traversalDistanceMeters' => $kpi->traversalDistanceMeters,
        ], 200);
    }

    public function predictStaffing(array $input): Response
    {
        try {
            $date = isset($input['targetDate']) ? new DateTimeImmutable((string)$input['targetDate']) : new DateTimeImmutable();
        } catch (\Throwable $e) {
            return new Response(['error' => 'Invalid targetDate'], 400);
        }

        $engine = new PredictiveSchedulingEngine();
        $schedule = $engine->generateStaffingRecommendation(
            $date,
            (int)($input['projectedInboundVolume'] ?? 0),
            (int)($input['projectedOutboundVolume'] ?? 0),
            (float)($input['averageOperatorTargetPicks'] ?? 50.0),
            (float)($input['shiftDurationHours'] ?? 8.0)
        );

        return new Response([
            'scheduleId' => $schedule->scheduleId,
            'targetDate' => $schedule->targetDate->format(DATE_ATOM),
            'projectedInboundVolume' => $schedule->projectedInboundVolume,
            'projectedOutboundVolume' => $schedule->projectedOutboundVolume,
            'recommendedHeadcount' => $schedule->recommendedHeadcount,
            'status' => $schedule->status,
        ], 200);
    }
}
