<?php

namespace InventoryApp\Domain\Procurement\Services;

use InventoryApp\Domain\Procurement\Repositories\ReorderPolicyRepositoryInterface;
use InventoryApp\Domain\Procurement\Repositories\PurchaseOrderRepositoryInterface;
use InventoryApp\Domain\Procurement\Events\ReorderPointReachedEvent;
use InventoryApp\Domain\Procurement\Aggregates\PurchaseOrder;
use InventoryApp\Domain\Procurement\Entities\PurchaseOrderItem;
use InventoryApp\Domain\Procurement\Enums\PurchaseOrderStatus;
use InventoryApp\Domain\Inventory\ValueObjects\SKU;
use Psr\EventDispatcher\EventDispatcherInterface;
use DateTimeImmutable;
use Ramsey\Uuid\Uuid;

class ReorderPolicyService
{
    public function __construct(
        private readonly ReorderPolicyRepositoryInterface $reorderPolicyRepository,
        private readonly PurchaseOrderRepositoryInterface $poRepository,
        private readonly EventDispatcherInterface $events
    ) {}

    public function evaluatePolicies(
        string $tenantId,
        ReorderPointForecaster $forecaster,
        \InventoryApp\Domain\Inventory\Repositories\ProductRepositoryInterface $productRepo,
        \InventoryApp\Domain\Inventory\Repositories\LedgerRepositoryInterface $ledgerRepo,
        int $windowDays = 30
    ): array {
        $policies = $this->reorderPolicyRepository->findAll();

        // ⚡ Bolt: Pre-fetch all related products to prevent N+1 queries in the loop
        $products = [];
        if (!empty($policies)) {
            $skus = array_map(fn($p) => $p->sku, $policies);
            // The repository's findBySkus method correctly returns an array indexed by SKU string.
            $products = $productRepo->findBySkus($skus);
        }

        // ⚡ Bolt: Lazy-load POs and pending PO lookup only when needed to avoid memory bloat
        $allPos = null;
        $pendingPoLookup = null;

        $results = [];
        $policiesToSave = [];

        foreach ($policies as $policy) {
            $rop = $policy->reorderPoint;
            $skuStr = $policy->sku->getValue();
            $product = $products[$skuStr] ?? null;

            if ($policy->dynamicRopEnabled) {
                try {
                    $newRop = $forecaster->forecastReorderPoint(
                        $policy->sku->getValue(),
                        $policy->locationId,
                        5, // default leadTimeDays
                        $policy->safetyStock,
                        $windowDays,
                        $tenantId,
                        $product
                    );
                    $policy->updateReorderPoint($newRop);
                    // ⚡ Bolt: Collect updated policy for bulk save to avoid N+1 DB saves
                    $policiesToSave[] = $policy;
                    $rop = $newRop;
                } catch (\Exception $e) {
                    error_log("Error forecasting ROP for SKU {$policy->sku->getValue()}: " . $e->getMessage());
                }
            }

            $currentQty = 0;
            if ($product) {
                $locationIdObj = new \InventoryApp\Domain\Inventory\ValueObjects\LocationId($policy->locationId);
                $currentQty = $product->getStockAt($locationIdObj)->getStockQuantity()->getValue();
            }

            $triggered = false;
            $reason = "";

            if ($policy->shouldReorder($currentQty)) {
                if ($pendingPoLookup === null) {
                    $allPos = $this->poRepository->findActiveByTenant($tenantId);
                    $pendingPoLookup = [];
                    foreach ($allPos as $po) {
                        foreach ($po->getItems() as $item) {
                            if ($item->getReceivedQuantity() < $item->quantity) {
                                // ⚡ Bolt: Include tenant ID in cache key to safely support multi-tenant processing
                                $pendingPoLookup[$po->tenantId][$po->locationId][$item->variantId] = true;
                            }
                        }
                    }
                }

                $alreadyOrdered = isset($pendingPoLookup[$tenantId][$policy->locationId][$skuStr]);

                if (!$alreadyOrdered) {
                    // Update our lookup table to prevent multiple POs being drafted in the same run for the same item
                    $pendingPoLookup[$tenantId][$policy->locationId][$skuStr] = true;
                    $poNumber = 'AUTO-REORDER-' . $skuStr . '-' . strtoupper(base_convert((string)time(), 10, 36));
                    $poId = Uuid::uuid4()->toString();
                    $itemId = Uuid::uuid4()->toString();

                    $item = new PurchaseOrderItem(
                        $itemId,
                        $skuStr,
                        $policy->reorderQuantity,
                        0,
                        0
                    );

                    $po = new PurchaseOrder(
                        $poId,
                        $poNumber,
                        'AUTO-SYSTEM-VENDOR',
                        $tenantId,
                        $policy->locationId,
                        PurchaseOrderStatus::Draft,
                        [$item]
                    );

                    $this->poRepository->save($po);
                    $triggered = true;
                } else {
                    $reason = "Open purchase order already exists to prevent duplicate ordering";
                }
            }

            $results[] = [
                'sku'          => $skuStr,
                'locationId'   => $policy->locationId,
                'reorderPoint' => $rop,
                'triggered'    => $triggered,
                'reason'       => $reason
            ];
        }

        if (!empty($policiesToSave)) {
            $this->reorderPolicyRepository->saveAll($policiesToSave);
        }

        return $results;
    }

    public function checkPolicy(
        string $skuStr,
        string $locationId,
        int $currentQuantity,
        ?string $tenantId = null
    ): void {
        $sku = new SKU($skuStr);
        $policy = $this->reorderPolicyRepository->findBySkuAndLocation($sku, $locationId);
        if (!$policy) {
            return;
        }

        if ($policy->shouldReorder($currentQuantity)) {
            // 1. Dispatch Event
            $event = new ReorderPointReachedEvent(
                $skuStr,
                $locationId,
                $currentQuantity,
                $policy->reorderPoint,
                $policy->reorderQuantity,
                new DateTimeImmutable()
            );
            $this->events->dispatch($event);

            // Draft POs are tenant data: use the caller's tenant, else the authenticated
            // request's, and never write one to a guessed tenant.
            $tenantId = self::resolveTenantId($tenantId);
            if ($tenantId === null) {
                error_log("Skipping auto-reorder draft PO for {$skuStr} at {$locationId}: no tenant context");
                return;
            }

            // 2. Check if a draft/approved/sent purchase order already exists for this vendor/location and includes this sku
            $allPos = $this->poRepository->findActiveByTenant($tenantId);
            $alreadyOrdered = false;
            foreach ($allPos as $po) {
                if ($po->tenantId !== $tenantId || $po->locationId !== $locationId) {
                    continue;
                }
                foreach ($po->getItems() as $item) {
                    if ($item->variantId === $skuStr && $item->getReceivedQuantity() < $item->quantity) {
                        $alreadyOrdered = true;
                        break 2;
                    }
                }
            }

            if (!$alreadyOrdered) {
                // Automatically create a draft purchase order!
                $poNumber = 'AUTO-REORDER-' . $skuStr . '-' . strtoupper(base_convert((string)time(), 10, 36));
                $poId = Uuid::uuid4()->toString();
                $itemId = Uuid::uuid4()->toString();

                $item = new PurchaseOrderItem(
                    $itemId,
                    $skuStr,
                    $policy->reorderQuantity,
                    0, // unitCostCents
                    0  // receivedQuantity
                );

                $po = new PurchaseOrder(
                    $poId,
                    $poNumber,
                    'AUTO-SYSTEM-VENDOR',
                    $tenantId,
                    $locationId,
                    PurchaseOrderStatus::Draft,
                    [$item]
                );

                $this->poRepository->save($po);
            }
        }
    }

    private static function resolveTenantId(?string $tenantId): ?string
    {
        foreach ([$tenantId, $_SERVER['auth.tenant_id'] ?? null] as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }
        return null;
    }
}
