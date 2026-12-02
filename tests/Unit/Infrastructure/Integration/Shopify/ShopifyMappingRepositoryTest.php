<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\Integration\Shopify;

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use InventoryApp\Infrastructure\Integration\Shopify\ShopifyMappingRepository;
use PHPUnit\Framework\TestCase;

class ShopifyMappingRepositoryTest extends TestCase
{
    private ShopifyMappingRepository $repo;

    protected function setUp(): void
    {
        $capsule = new Capsule();
        $capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        $schema = Capsule::schema();
        $schema->create('shopify_sku_mappings', function (Blueprint $table) {
            $table->string('sku')->primary();
            $table->string('shopify_inventory_item_id');
        });
        $schema->create('shopify_location_mappings', function (Blueprint $table) {
            $table->string('shopify_location_id')->primary();
            $table->string('our_location_id');
        });

        Capsule::table('shopify_sku_mappings')->insert([
            ['sku' => 'SKU-1', 'shopify_inventory_item_id' => 'inv-101'],
            ['sku' => 'SKU-2', 'shopify_inventory_item_id' => 'inv-102'],
        ]);
        Capsule::table('shopify_location_mappings')->insert([
            ['shopify_location_id' => 'shop-loc-1', 'our_location_id' => 'WH-1'],
            ['shopify_location_id' => 'shop-loc-2', 'our_location_id' => 'WH-2'],
        ]);

        $this->repo = new ShopifyMappingRepository();
    }

    public function testPreloadAndLookupSkuMappingsIncludingNegativeCacheAndSaveInvalidation(): void
    {
        // Empty input no-ops
        $this->repo->preloadShopifyInventoryItemIds([]);
        $this->repo->preloadSkuIds([]);

        $this->repo->preloadShopifyInventoryItemIds(['SKU-1', 'SKU-MISSING', '']);
        // Second call hits cache (no missing items)
        $this->repo->preloadShopifyInventoryItemIds(['SKU-1', 'SKU-MISSING']);

        $this->assertSame('inv-101', $this->repo->findShopifyInventoryItemId('SKU-1'));
        $this->assertNull($this->repo->findShopifyInventoryItemId('SKU-MISSING'));

        // Preload via preloadSkuIds for uncached SKU-2 and SKU-NONE
        $this->repo->preloadSkuIds(['SKU-2', 'SKU-NONE']);
        $this->repo->preloadSkuIds(['SKU-2']); // already cached branch
        $this->assertSame('inv-102', $this->repo->findShopifyInventoryItemId('SKU-2'));
        $this->assertNull($this->repo->findShopifyInventoryItemId('SKU-NONE'));

        // Uncached direct lookup
        $this->assertNull($this->repo->findShopifyInventoryItemId('SKU-DIRECT-MISS'));

        // saveSkuMapping persists and invalidates cache
        $this->repo->saveSkuMapping('SKU-MISSING', 'inv-999');
        $this->assertSame('inv-999', $this->repo->findShopifyInventoryItemId('SKU-MISSING'));
    }

    public function testPreloadAndLookupLocationMappingsForwardAndReverse(): void
    {
        $this->repo->preloadShopifyLocationIds([]);
        $this->repo->preloadShopifyLocationIds(['shop-loc-1', 'shop-loc-missing', '']);
        $this->repo->preloadShopifyLocationIds(['shop-loc-1']); // cache hit branch

        $this->assertSame('WH-1', $this->repo->findLocationId('shop-loc-1'));
        $this->assertNull($this->repo->findLocationId('shop-loc-missing'));
        // Direct uncached lookup
        $this->assertSame('WH-2', $this->repo->findLocationId('shop-loc-2'));

        // Reverse preload & lookup
        $this->repo->preloadReverseLocationIds(['WH-1', 'WH-MISSING']);
        $this->repo->preloadReverseLocationIds(['WH-1']); // cache hit branch
        $this->assertSame('shop-loc-1', $this->repo->findShopifyLocationId('WH-1'));
        $this->assertNull($this->repo->findShopifyLocationId('WH-MISSING'));
        // Direct uncached reverse lookup
        $this->assertSame('shop-loc-2', $this->repo->findShopifyLocationId('WH-2'));
    }
}
