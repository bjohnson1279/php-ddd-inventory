<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Inventory\Services;

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use InventoryApp\Domain\Inventory\Services\SlottingOptimizer;
use PHPUnit\Framework\TestCase;

class SlottingOptimizerTest extends TestCase
{
    private string|false $previousSidecarUrl;

    protected function setUp(): void
    {
        $this->previousSidecarUrl = getenv('PYTHON_SIDECAR_URL');
        // Force immediate connection refusal so local fallback heuristic executes fast
        putenv('PYTHON_SIDECAR_URL=http://127.0.0.1:1/optimize');

        $capsule = new Capsule();
        $capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        $schema = Capsule::schema();
        $schema->create('warehouse_locations', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('warehouse_id')->nullable();
            $table->string('aisle')->nullable();
            $table->integer('grid_x')->default(0);
            $table->integer('grid_y')->default(0);
        });
        $schema->create('ledger_entries', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('variant_id');
            $table->integer('quantity');
            $table->text('metadata')->nullable();
            $table->string('occurred_at');
        });
        $schema->create('products', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('sku');
        });
        $schema->create('product_locations', function (Blueprint $table) {
            $table->string('product_id');
            $table->string('location_id');
        });
    }

    protected function tearDown(): void
    {
        if ($this->previousSidecarUrl === false) {
            putenv('PYTHON_SIDECAR_URL');
        } else {
            putenv('PYTHON_SIDECAR_URL=' . $this->previousSidecarUrl);
        }
    }

    public function testReturnsEmptyWhenNoLocationsExist(): void
    {
        $optimizer = new SlottingOptimizer();
        $this->assertSame([], $optimizer->generateSuggestions());
    }

    public function testReturnsEmptyWhenNoProductLocationsExist(): void
    {
        Capsule::table('warehouse_locations')->insert([
            'id' => 'LOC-1',
            'warehouse_id' => 'WH-1',
            'aisle' => 'A01',
            'grid_x' => 1,
            'grid_y' => 1,
        ]);

        $optimizer = new SlottingOptimizer();
        $this->assertSame([], $optimizer->generateSuggestions());
    }

    public function testFallbackHeuristicRecommendsSwapsAndEmptyCloserBins(): void
    {
        // Locations: LOC-CLOSE (dist 2), LOC-EMPTY (dist 1, same WH), LOC-OTHER-WH (empty, dist 1, diff WH),
        // LOC-FAR (grid 0,0 -> aisle fallback A20 => dist 20), LOC-MID (dist 10), LOC-IDLE (dist 15)
        Capsule::table('warehouse_locations')->insert([
            ['id' => 'LOC-EMPTY', 'warehouse_id' => 'WH-1', 'aisle' => 'A01', 'grid_x' => 1, 'grid_y' => 0],
            ['id' => 'LOC-CLOSE', 'warehouse_id' => 'WH-1', 'aisle' => 'A02', 'grid_x' => 2, 'grid_y' => 0],
            ['id' => 'LOC-MID', 'warehouse_id' => 'WH-1', 'aisle' => 'A10', 'grid_x' => 6, 'grid_y' => 4],
            ['id' => 'LOC-IDLE', 'warehouse_id' => 'WH-1', 'aisle' => 'A15', 'grid_x' => 10, 'grid_y' => 5],
            ['id' => 'LOC-FAR', 'warehouse_id' => 'WH-1', 'aisle' => 'A20', 'grid_x' => 0, 'grid_y' => 0],
            ['id' => 'LOC-OTHER-WH', 'warehouse_id' => 'WH-2', 'aisle' => 'A01', 'grid_x' => 0, 'grid_y' => 1],
        ]);

        Capsule::table('products')->insert([
            ['id' => 'p-fast', 'sku' => 'SKU-FAST'],
            ['id' => 'p-med', 'sku' => 'SKU-MED'],
            ['id' => 'p-slow', 'sku' => 'SKU-SLOW'],
            ['id' => 'p-zero', 'sku' => 'SKU-ZERO'],
        ]);

        Capsule::table('product_locations')->insert([
            ['product_id' => 'p-fast', 'location_id' => 'LOC-FAR'],
            ['product_id' => 'p-med', 'location_id' => 'LOC-MID'],
            ['product_id' => 'p-slow', 'location_id' => 'LOC-CLOSE'],
            ['product_id' => 'p-zero', 'location_id' => 'LOC-IDLE'],
        ]);

        $recent = (new \DateTimeImmutable('-2 days'))->format('Y-m-d H:i:s');
        Capsule::table('ledger_entries')->insert([
            [
                'id' => 'le-1',
                'variant_id' => 'SKU-FAST',
                'quantity' => -50,
                'metadata' => json_encode(['locationId' => 'LOC-FAR']),
                'occurred_at' => $recent,
            ],
            [
                'id' => 'le-2',
                'variant_id' => 'SKU-MED',
                'quantity' => -20,
                'metadata' => json_encode(['locationId' => 'LOC-MID']),
                'occurred_at' => 'invalid-date-string',
            ],
            [
                'id' => 'le-3',
                'variant_id' => 'SKU-SLOW',
                'quantity' => -2,
                'metadata' => json_encode(['locationId' => 'LOC-CLOSE']),
                'occurred_at' => $recent,
            ],
        ]);

        $optimizer = new SlottingOptimizer();
        $suggestions = $optimizer->generateSuggestions();

        // SKU-FAST (dist 20, vel 50) should move to LOC-EMPTY (dist 1) => savings = 50 * 19 * 2 = 1900
        // SKU-MED (dist 10, vel 20) should swap with SKU-SLOW at LOC-CLOSE (dist 2) => savings = 20 * 8 * 2 = 320
        $this->assertCount(2, $suggestions);

        $this->assertSame('SKU-FAST', $suggestions[0]['sku']);
        $this->assertSame('LOC-FAR', $suggestions[0]['currentLocationId']);
        $this->assertSame(20, $suggestions[0]['currentDistance']);
        $this->assertSame('LOC-EMPTY', $suggestions[0]['recommendedLocationId']);
        $this->assertNull($suggestions[0]['potentialSwapSku']);
        $this->assertSame(1900, $suggestions[0]['estimatedSavings']);

        $this->assertSame('SKU-MED', $suggestions[1]['sku']);
        $this->assertSame('LOC-MID', $suggestions[1]['currentLocationId']);
        $this->assertSame('LOC-CLOSE', $suggestions[1]['recommendedLocationId']);
        $this->assertSame('SKU-SLOW', $suggestions[1]['potentialSwapSku']);
        $this->assertSame(320, $suggestions[1]['estimatedSavings']);
    }
}
