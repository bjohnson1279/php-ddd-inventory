<?php

namespace InventoryApp\Infrastructure\Http\Controllers;

use InventoryApp\Infrastructure\Http\Response;
use InventoryApp\Infrastructure\Http\RequestInterface;
use Illuminate\Database\Capsule\Manager as DB;
use Exception;

class ReportController
{
    public function valuation(RequestInterface $request, string $tenantId)
    {
        try {
            $authUserTenantId = $_SERVER['auth.tenant_id'] ?? null;
            if ($authUserTenantId === null || ($authUserTenantId !== 'system' && $authUserTenantId !== $tenantId)) {
                return new Response(['error' => 'Unauthorized access to tenant report'], 403);
            }

            // 1. Fetch all products for tenant (including 'system' catalog-synced rows)
            $products = DB::table('products')->whereIn('tenant_id', [$tenantId, 'system'])->get(['id', 'sku', 'name', 'reorder_threshold']);
            $productIds = $products->pluck('id')->toArray();
            $productSkus = $products->pluck('sku')->toArray();

            // Fetch all locations to initialize location names
            // ⚡ Bolt: Use pluck() directly to retrieve key-value pairs without hydrating intermediate stdClass objects
            $locations = DB::table('locations')->pluck('name', 'id');
            $locations = is_array($locations) ? $locations : $locations->toArray();

            // Fetch ALL stock locations for these products once (to avoid N+1)
            $allStocks = $this->fetchStocksMap($productIds);

            // Fetch ALL active cost layers for these products once
            $allLayers = $this->fetchCostLayersMap($tenantId, $productSkus);

            // Fetch ALL catalog variants for these products once
            $catalogVariants = $this->fetchCatalogVariantsMap($productSkus);

            $method = strtoupper((string)($request->query('method') ?: 'FIFO'));
            $reportData = $this->buildReportData($products, $locations, $allStocks, $allLayers, $catalogVariants, $method);
            // ⚡ Bolt Optimization: Use keyBy with explicit closure for string casting to avoid array instantiation overhead
            $reportData['recent_activity'] = $this->getRecentActivity($tenantId, $products->keyBy(fn($item) => (string)$item->id));

            return new Response($reportData, 200);
        } catch (Exception $e) {
            if (!($e instanceof \InvalidArgumentException || $e instanceof \ValidationException || $e instanceof \DomainException)) {
                error_log('[ReportController] ' . $e->getMessage());
                return new Response(['error' => 'An internal server error occurred.'], 500);
            }
            return new Response(['error' => $e->getMessage()], 400);
        }
    }

    private function fetchStocksMap(array $productIds): \Illuminate\Support\Collection
    {
        if (empty($productIds)) {
            return collect([]);
        }
        $results = [];
        foreach (array_chunk($productIds, 500) as $chunk) {
            $chunkResults = DB::table('product_locations')
                ->whereIn('product_id', $chunk)
                ->get(['product_id', 'location_id', 'stock_quantity'])
                ->all();
            array_push($results, ...$chunkResults);
        }
        return collect($results)->groupBy('product_id');
    }

    private function fetchCostLayersMap(string $tenantId, array $productSkus): \Illuminate\Support\Collection
    {
        if (empty($productSkus)) {
            return collect([]);
        }
        $results = [];
        foreach (array_chunk($productSkus, 500) as $chunk) {
            $chunkResults = DB::table('inventory_cost_layers')
                ->whereIn('tenant_id', [$tenantId, 'system'])
                ->whereIn('variant_id', $chunk)
                ->get(['variant_id', 'original_quantity', 'remaining_quantity', 'unit_cost_cents', 'received_at'])
                ->all();
            array_push($results, ...$chunkResults);
        }
        return collect($results)->groupBy('variant_id');
    }

    private function fetchCatalogVariantsMap(array $productSkus): \Illuminate\Support\Collection
    {
        if (empty($productSkus)) {
            return collect([]);
        }
        $results = [];
        foreach (array_chunk($productSkus, 500) as $chunk) {
            $chunkResults = DB::table('catalog_variants')
                ->whereIn('sku', $chunk)
                // ⚡ Bolt: Use pluck() to prevent massive stdClass object hydration
                ->pluck('price', 'sku')
                ->all();
            foreach ($chunkResults as $sku => $price) {
                $results[(string)$sku] = (object)['sku' => (string)$sku, 'price' => (float)$price];
            }
        }
        return collect($results);
    }

    private function buildReportData(
        \Illuminate\Support\Collection $products,
        array $locations,
        \Illuminate\Support\Collection $allStocks,
        \Illuminate\Support\Collection $allLayers,
        \Illuminate\Support\Collection $catalogVariants,
        string $method = 'FIFO'
    ): array {
        $data = [
            'method'                     => $method,
            'total_valuation_fifo_cents' => 0,
            'total_valuation_lifo_cents' => 0,
            'total_valuation_wac_cents'  => 0,
            'total_items_count'          => 0,
            'low_stock_alerts_count'     => 0,
            'low_stock_items'            => [],
            'valuation_by_location'      => [],
            'items'                      => [],
        ];

        $locationValuations = [];

        foreach ($products as $p) {
            // Get stock at all locations for this product
            $stocks = $allStocks->get($p->id, collect([]));
            $totalStock = $this->processProductStocks($stocks, $locations, $locationValuations);
            $data['total_items_count'] += $totalStock;

            $this->checkLowStockAlerts($p, $totalStock, $data['low_stock_alerts_count'], $data['low_stock_items']);

            // Fetch all received cost layers for this product variant
            $layers = $allLayers->get($p->sku, collect([]))->toArray();
            $totalLayersQty = 0;
            $totalLayersCost = 0;
            foreach ($layers as $l) {
                $q = (int)($l->original_quantity ?? $l->remaining_quantity ?? 0);
                $totalLayersQty += $q;
                $totalLayersCost += ($q * (int)$l->unit_cost_cents);
            }
            $wacUnitCents = $totalLayersQty > 0
                ? (int)round($totalLayersCost / $totalLayersQty)
                : $this->calculateWacUnitCents($layers, $p->sku, $catalogVariants);
            $wacVal = $totalLayersQty > 0
                ? (int)round(($totalLayersCost / $totalLayersQty) * $totalStock)
                : ($totalStock * $wacUnitCents);

            $data['total_valuation_wac_cents'] += $wacVal;
            $this->addLocationValuations($stocks, $wacUnitCents, $locationValuations);

            // Compute FIFO (newest layers remain) and LIFO (oldest layers remain) using original_quantity
            $layersForVal = [];
            foreach (array_values($layers) as $idx => $l) {
                $layersForVal[] = (object)[
                    'idx' => $idx,
                    'remaining_quantity' => (int)($l->original_quantity ?? $l->remaining_quantity ?? 0),
                    'unit_cost_cents' => (int)$l->unit_cost_cents,
                    'received_at' => (string)$l->received_at,
                ];
            }

            // Sort layers by received_at DESC, then insertion order DESC (newest first) for FIFO remaining stock
            usort($layersForVal, function ($a, $b) {
                $cmp = strcmp($b->received_at, $a->received_at);
                return $cmp !== 0 ? $cmp : ($b->idx <=> $a->idx);
            });
            $fifoVal = $this->calculateFifoValuation($layersForVal, $totalStock, $wacUnitCents);
            $data['total_valuation_fifo_cents'] += $fifoVal;

            // Reverse for LIFO (oldest first remain)
            $lifoLayers = array_reverse($layersForVal);
            $lifoVal = $this->calculateLifoValuation($lifoLayers, $totalStock, $wacUnitCents);
            $data['total_valuation_lifo_cents'] += $lifoVal;

            $selectedVal = match ($method) {
                'LIFO' => $lifoVal,
                'WAC', 'WEIGHTED_AVERAGE' => $wacVal,
                default => $fifoVal,
            };

            $data['items'][] = [
                'sku'             => $p->sku,
                'name'            => $p->name,
                'totalQuantity'   => $totalStock,
                'quantity'        => $totalStock,
                'totalValueCents' => $selectedVal,
                'unitCostCents'   => $totalStock > 0 ? (int)round($selectedVal / $totalStock) : 0,
                'fifoValueCents'  => $fifoVal,
                'lifoValueCents'  => $lifoVal,
                'wacValueCents'   => $wacVal,
            ];
        }

        $data['valuation_by_location'] = array_values($locationValuations);
        return $data;
    }

    private function processProductStocks(iterable $stocks, array $locations, array &$locationValuations): int
    {
        $totalStock = 0;
        foreach ($stocks as $s) {
            $totalStock += (int)$s->stock_quantity;

            // Initialize location valuation tracking
            if (!isset($locationValuations[$s->location_id])) {
                // Ensure key is cast to string as arrays keyed by integer strings are converted to integers in PHP
                $locName = $locations[(string)$s->location_id] ?? $s->location_id;
                $locationValuations[$s->location_id] = [
                    'location_id' => $s->location_id,
                    'name'        => $locName,
                    'valuation'   => 0
                ];
            }
        }
        return $totalStock;
    }

    private function checkLowStockAlerts(object $product, int $totalStock, int &$lowStockAlerts, array &$lowStockItems): void
    {
        if ($totalStock <= (int)$product->reorder_threshold) {
            $lowStockAlerts++;
            $lowStockItems[] = [
                'id'                => $product->id,
                'name'              => $product->name,
                'sku'               => $product->sku,
                'current_stock'     => $totalStock,
                'reorder_threshold' => (int)$product->reorder_threshold
            ];
        }
    }

    private function calculateWacUnitCents(array $layers, string $sku, $catalogVariants = null): int
    {
        // ⚡ Bolt: Use a single foreach loop to calculate total quantity and cost instead of
        // array_sum/array_column/array_map to avoid multiple O(N) passes and intermediate array allocations.
        $totalLayersQty = 0;
        $totalLayersCost = 0;
        foreach ($layers as $l) {
            $totalLayersQty += $l->remaining_quantity;
            $totalLayersCost += ($l->remaining_quantity * $l->unit_cost_cents);
        }

        // 1. Compute WAC (Weighted Average Cost)
        $wacUnitCents = 1000; // default $10.00
        if ($totalLayersQty > 0) {
            $wacUnitCents = (int)($totalLayersCost / $totalLayersQty);
        } else {
            // fallback to catalog price
            if ($catalogVariants !== null) {
                $catalogVariant = $catalogVariants->get($sku);
            } else {
                $catalogVariant = DB::table('catalog_variants')->where('sku', $sku)->first();
            }
            if ($catalogVariant) {
                $wacUnitCents = (int)($catalogVariant->price * 100);
            }
        }

        return $wacUnitCents;
    }

    private function addLocationValuations(iterable $stocks, int $wacUnitCents, array &$locationValuations): void
    {
        // Add to location valuation breakdown
        foreach ($stocks as $s) {
            $locationValuations[$s->location_id]['valuation'] += ((int)$s->stock_quantity * $wacUnitCents);
        }
    }

    private function calculateFifoValuation(array $layers, int $totalStock, int $wacUnitCents): int
    {
        // 2. Compute FIFO Valuation (valuation of remaining inventory)
        // Since FIFO consumes the oldest first, the remaining stock belongs to the newest layers.
        $remainingToVal = $totalStock;
        $fifoValuation = 0;
        foreach ($layers as $l) {
            if ($remainingToVal <= 0) break;
            $qtyToTake = min($remainingToVal, (int)$l->remaining_quantity);
            $fifoValuation += $qtyToTake * (int)$l->unit_cost_cents;
            $remainingToVal -= $qtyToTake;
        }
        // If remaining stock exceeds cost layers, value the rest at average cost
        if ($remainingToVal > 0) {
            $fifoValuation += $remainingToVal * $wacUnitCents;
        }
        return $fifoValuation;
    }

    private function calculateLifoValuation(array $layers, int $totalStock, int $wacUnitCents): int
    {
        // 3. Compute LIFO Valuation (valuation of remaining inventory)
        // Since LIFO consumes the newest first, the remaining stock belongs to the oldest layers.
        $remainingToVal = $totalStock;
        $lifoValuation = 0;
        foreach ($layers as $l) {
            if ($remainingToVal <= 0) break;
            $qtyToTake = min($remainingToVal, (int)$l->remaining_quantity);
            $lifoValuation += $qtyToTake * (int)$l->unit_cost_cents;
            $remainingToVal -= $qtyToTake;
        }
        if ($remainingToVal > 0) {
            $lifoValuation += $remainingToVal * $wacUnitCents;
        }
        return $lifoValuation;
    }

    private function getRecentActivity(string $tenantId, \Illuminate\Support\Collection $products): array
    {
        // Fetch recent transaction activity
        $transactions = DB::table('inventory_transactions')
            ->where('tenant_id', $tenantId)
            ->orderBy('created_at', 'desc')
            ->limit(5)
            ->get(['id', 'product_id', 'type', 'quantity_change', 'condition', 'created_at']);

        if ($transactions->isEmpty()) {
            return [];
        }

        // Bolt optimization: Re-use the already-fetched products collection from the parent
        // valuation method instead of executing a redundant database query here.
        // This completely eliminates the product query.

        $activity = [];
        foreach ($transactions as $t) {
            $prod = $products->get($t->product_id);
            $activity[] = [
                'id'              => $t->id,
                'product_name'    => $prod ? $prod->name : $t->product_id,
                'sku'             => $prod ? $prod->sku : '',
                'type'            => $t->type,
                'quantity_change' => (int)$t->quantity_change,
                'condition'       => $t->condition,
                'created_at'      => $t->created_at
            ];
        }

        return $activity;
    }

    public function createReportDefinition(RequestInterface $request, string $tenantId)
    {
        try {
            $body = json_decode($request->getBody(), true);
            $id = \Ramsey\Uuid\Uuid::uuid4()->toString();
            DB::table('report_definitions')->insert([
                'id' => $id,
                'tenant_id' => $tenantId,
                'name' => $body['name'] ?? 'Unnamed Report',
                'description' => $body['description'] ?? null,
                'type' => $body['type'] ?? 'CUSTOM',
                'filters' => json_encode($body['filters'] ?? []),
                'grouping' => json_encode($body['grouping'] ?? []),
                'created_by' => $_SERVER['auth.user_id'] ?? 'system',
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s')
            ]);
            return new Response(['success' => true, 'id' => $id], 201);
        } catch (Exception $e) {
            error_log('[ReportController] ' . $e->getMessage());
            return new Response(['error' => 'An internal server error occurred.'], 500);
        }
    }

    public function listReportDefinitions(RequestInterface $request, string $tenantId)
    {
        try {
            $reports = DB::table('report_definitions')->where('tenant_id', $tenantId)->get();
            return new Response(['reports' => $reports], 200);
        } catch (Exception $e) {
            error_log('[ReportController] ' . $e->getMessage());
            return new Response(['error' => 'An internal server error occurred.'], 500);
        }
    }

    public function scheduleReport(RequestInterface $request, string $tenantId, string $reportId)
    {
        try {
            if (!DB::table('report_definitions')->where('id', $reportId)->where('tenant_id', $tenantId)->exists()) {
                return new Response(['error' => 'Report not found or unauthorized'], 404);
            }
            $body = json_decode($request->getBody(), true);
            $id = \Ramsey\Uuid\Uuid::uuid4()->toString();
            DB::table('report_schedules')->insert([
                'id' => $id,
                'report_definition_id' => $reportId,
                'cron_expression' => $body['cronExpression'] ?? '0 0 * * *',
                'delivery_method' => $body['deliveryMethod'] ?? 'INTERNAL',
                'next_run_at' => date('Y-m-d H:i:s', strtotime('+1 hour')),
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s')
            ]);
            return new Response(['success' => true, 'schedule_id' => $id], 201);
        } catch (Exception $e) {
            error_log('[ReportController] ' . $e->getMessage());
            return new Response(['error' => 'An internal server error occurred.'], 500);
        }
    }

    public function executeReport(RequestInterface $request, string $tenantId, string $reportId)
    {
        try {
            if (!DB::table('report_definitions')->where('id', $reportId)->where('tenant_id', $tenantId)->exists()) {
                return new Response(['error' => 'Report not found or unauthorized'], 404);
            }
            $body = json_decode($request->getBody(), true);
            $id = \Ramsey\Uuid\Uuid::uuid4()->toString();
            DB::table('report_executions')->insert([
                'id' => $id,
                'report_definition_id' => $reportId,
                'status' => 'PENDING',
                'format' => $body['format'] ?? 'csv',
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => date('Y-m-d H:i:s')
            ]);
            return new Response(['success' => true, 'executionId' => $id], 202);
        } catch (Exception $e) {
            error_log('[ReportController] ' . $e->getMessage());
            return new Response(['error' => 'An internal server error occurred.'], 500);
        }
    }

    public function getSharedLink(RequestInterface $request, string $token)
    {
        try {
            $link = DB::table('shared_report_links')->where('token', $token)->first();
            if (!$link) return new Response(['error' => 'Link not found'], 404);
            if (strtotime($link->expires_at) < time()) return new Response(['error' => 'Link expired'], 403);
            
            $execution = DB::table('report_executions')->where('id', $link->report_execution_id)->first();
            return new Response(['success' => true, 'fileUrl' => $execution->file_url], 200);
        } catch (Exception $e) {
            error_log('[ReportController] ' . $e->getMessage());
            return new Response(['error' => 'An internal server error occurred.'], 500);
        }
    }
}
