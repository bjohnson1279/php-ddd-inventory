<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Inventory\Services;

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use InventoryApp\Domain\Inventory\Entities\AuditDiscrepancy;
use InventoryApp\Domain\Inventory\Repositories\AuditDiscrepancyRepositoryInterface;
use InventoryApp\Domain\Inventory\Services\AuditProcessorService;
use InventoryApp\Infrastructure\Models\AuditDiscrepancyModel;
use InventoryApp\Infrastructure\Models\JournalEntryModel;
use InventoryApp\Infrastructure\Models\LedgerEntryModel;
use InventoryApp\Infrastructure\Models\ProductModel;
use PHPUnit\Framework\TestCase;

class AuditProcessorServiceTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $savedEnv = [];

    private const ENV_KEYS = [
        'SHOPIFY_SHOP_URL',
        'SHOPIFY_ACCESS_TOKEN',
        'QUICKBOOKS_ACCESS_TOKEN',
        'XERO_ACCESS_TOKEN',
        'NETSUITE_ACCESS_TOKEN',
    ];

    protected function setUp(): void
    {
        foreach (self::ENV_KEYS as $key) {
            $this->savedEnv[$key] = [
                'getenv' => getenv($key),
                'env' => $_ENV[$key] ?? null,
                'server' => $_SERVER[$key] ?? null,
            ];
            $this->setEnvVar($key, null);
        }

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
            $table->string('sku');
            $table->string('shopify_inventory_item_id');
        });
        $schema->create('shopify_location_mappings', function (Blueprint $table) {
            $table->string('our_location_id');
            $table->string('shopify_location_id');
        });
        $schema->create('products', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('tenant_id');
            $table->string('sku');
            $table->string('name')->nullable();
            $table->string('department')->nullable();
            $table->integer('reorder_threshold')->default(10);
            $table->integer('version_id')->default(1);
        });
        $schema->create('ledger_entries', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('tenant_id');
            $table->string('variant_id');
            $table->integer('quantity');
            $table->string('reason')->default('purchase_receipt');
            $table->string('actor_id')->default('sys');
            $table->string('reference_id')->nullable();
            $table->string('occurred_at')->nullable();
            $table->text('metadata')->nullable();
            $table->string('created_at')->nullable();
        });
        $schema->create('audit_discrepancies', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('tenant_id');
            $table->string('type');
            $table->string('reference_id');
            $table->string('external_ref_id')->nullable();
            $table->text('description');
            $table->string('status');
            $table->string('occurred_at')->nullable();
            $table->string('resolved_at')->nullable();
            $table->text('resolution_notes')->nullable();
        });
        $schema->create('journal_entries', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('tenant_id');
            $table->string('entry_date')->nullable();
            $table->string('description');
            $table->string('reference_id')->nullable();
            $table->string('method')->nullable();
            $table->text('lines')->nullable();
            $table->string('created_at');
        });
        foreach (['quickbooks_journal_mappings', 'xero_journal_mappings', 'netsuite_journal_mappings'] as $tbl) {
            $schema->create($tbl, function (Blueprint $table) {
                $table->string('journal_entry_id');
            });
        }
    }

    protected function tearDown(): void
    {
        foreach (self::ENV_KEYS as $key) {
            $saved = $this->savedEnv[$key];
            if ($saved['getenv'] === false) {
                putenv($key);
            } else {
                putenv("{$key}={$saved['getenv']}");
            }
            if ($saved['env'] === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $saved['env'];
            }
            if ($saved['server'] === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $saved['server'];
            }
        }
    }

    private function setEnvVar(string $key, ?string $value): void
    {
        if ($value === null) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);
        } else {
            putenv("{$key}={$value}");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }
    }

    public function testRunAuditReturnsZeroWhenNoIntegrationsConfigured(): void
    {
        $repo = $this->createMock(AuditDiscrepancyRepositoryInterface::class);
        $repo->expects($this->never())->method('save');

        $service = new AuditProcessorService($repo);
        $this->assertSame(
            ['shopifyDiscrepancies' => 0, 'accountingDiscrepancies' => 0],
            $service->runAudit('tenant-1')
        );
    }

    public function testRunAuditDetectsShopifyAndAccountingDiscrepanciesAndDeduplicates(): void
    {
        $this->setEnvVar('SHOPIFY_SHOP_URL', 'mock.myshopify.com');
        $this->setEnvVar('SHOPIFY_ACCESS_TOKEN', 'mock-token');
        $this->setEnvVar('QUICKBOOKS_ACCESS_TOKEN', 'qbo-token');
        $this->setEnvVar('XERO_ACCESS_TOKEN', 'xero-token');
        $this->setEnvVar('NETSUITE_ACCESS_TOKEN', 'ns-token');

        Capsule::table('shopify_sku_mappings')->insert([
            ['sku' => 'SKU-OK', 'shopify_inventory_item_id' => 'inv-1'],
            ['sku' => 'SKU-NEW-DIFF', 'shopify_inventory_item_id' => 'inv-2'],
            ['sku' => 'SKU-DUP-DIFF', 'shopify_inventory_item_id' => 'inv-3'],
            ['sku' => 'SKU-MISSING-PROD', 'shopify_inventory_item_id' => 'inv-4'],
        ]);
        Capsule::table('shopify_location_mappings')->insert([
            ['our_location_id' => 'WH-1', 'shopify_location_id' => 'shop-loc-1'],
        ]);

        ProductModel::create(['id' => 'p-ok', 'tenant_id' => 't1', 'sku' => 'SKU-OK']);
        ProductModel::create(['id' => 'p-new', 'tenant_id' => 't1', 'sku' => 'SKU-NEW-DIFF']);
        ProductModel::create(['id' => 'p-dup', 'tenant_id' => 't1', 'sku' => 'SKU-DUP-DIFF']);

        LedgerEntryModel::create([
            'id' => 'le-1',
            'tenant_id' => 't1',
            'variant_id' => 'p-new',
            'quantity' => 25,
            'metadata' => ['locationId' => 'WH-1'],
        ]);

        // Pre-existing open discrepancy for SKU-DUP-DIFF should be deduplicated
        AuditDiscrepancyModel::create([
            'id' => 'disc-existing-shop',
            'tenant_id' => 't1',
            'type' => 'SHOPIFY_STOCK_MISMATCH',
            'reference_id' => 'SKU-DUP-DIFF:WH-1',
            'description' => 'Existing open mismatch',
            'status' => 'OPEN',
        ]);

        $recent = (new \DateTimeImmutable('-1 day'))->format('Y-m-d H:i:s');
        JournalEntryModel::create(['id' => 'je-qbo', 'tenant_id' => 't1', 'description' => 'QBO mapped', 'created_at' => $recent]);
        JournalEntryModel::create(['id' => 'je-xero', 'tenant_id' => 't1', 'description' => 'Xero mapped', 'created_at' => $recent]);
        JournalEntryModel::create(['id' => 'je-ns', 'tenant_id' => 't1', 'description' => 'NS mapped', 'created_at' => $recent]);
        JournalEntryModel::create(['id' => 'je-unmapped', 'tenant_id' => 't1', 'description' => 'Missing ERP sync', 'created_at' => $recent]);
        JournalEntryModel::create(['id' => 'je-dup', 'tenant_id' => 't1', 'description' => 'Already flagged', 'created_at' => $recent]);

        Capsule::table('quickbooks_journal_mappings')->insert(['journal_entry_id' => 'je-qbo']);
        Capsule::table('xero_journal_mappings')->insert(['journal_entry_id' => 'je-xero']);
        Capsule::table('netsuite_journal_mappings')->insert(['journal_entry_id' => 'je-ns']);

        AuditDiscrepancyModel::create([
            'id' => 'disc-existing-je',
            'tenant_id' => 't1',
            'type' => 'ACCOUNTING_JOURNAL_MISSING',
            'reference_id' => 'je-dup',
            'description' => 'Already flagged',
            'status' => 'OPEN',
        ]);

        $saved = [];
        $repo = $this->createMock(AuditDiscrepancyRepositoryInterface::class);
        $repo->method('save')->willReturnCallback(function (AuditDiscrepancy $d) use (&$saved) {
            $saved[] = $d;
        });

        $service = new AuditProcessorService($repo);
        $counts = $service->runAudit('t1');

        $this->assertSame(['shopifyDiscrepancies' => 1, 'accountingDiscrepancies' => 1], $counts);
        $this->assertCount(2, $saved);
        $this->assertSame('SHOPIFY_STOCK_MISMATCH', $saved[0]->type);
        $this->assertSame('SKU-NEW-DIFF:WH-1', $saved[0]->referenceId);
        $this->assertSame('ACCOUNTING_JOURNAL_MISSING', $saved[1]->type);
        $this->assertSame('je-unmapped', $saved[1]->referenceId);
    }

    public function testResolveDiscrepancyHandlesGuardsAndSuccess(): void
    {
        $this->setEnvVar('SHOPIFY_SHOP_URL', 'mock.myshopify.com');
        $this->setEnvVar('SHOPIFY_ACCESS_TOKEN', 'mock-token');

        $open = new AuditDiscrepancy('d-open', 't1', 'SHOPIFY_STOCK_MISMATCH', 'SKU-1:WH-1', 'inv-1', 'Mismatch');
        $alreadyResolved = new AuditDiscrepancy('d-done', 't1', 'ACCOUNTING_JOURNAL_MISSING', 'je-1', null, 'Done', 'RESOLVED');

        $repo = $this->createMock(AuditDiscrepancyRepositoryInterface::class);
        $repo->method('find')->willReturnMap([
            ['missing', null],
            ['d-done', $alreadyResolved],
            ['d-open', $open],
        ]);
        $repo->expects($this->once())->method('save')->with($open);

        $service = new AuditProcessorService($repo);

        $this->assertFalse($service->resolveDiscrepancy('t1', 'missing', 'notes'));
        $this->assertFalse($service->resolveDiscrepancy('other-tenant', 'd-open', 'notes'));
        $this->assertFalse($service->resolveDiscrepancy('t1', 'd-done', 'notes'));

        $this->assertTrue($service->resolveDiscrepancy('t1', 'd-open', 'Synced manually'));
        $this->assertSame('RESOLVED', $open->status);
        $this->assertSame('Synced manually', $open->resolutionNotes);
    }
}
