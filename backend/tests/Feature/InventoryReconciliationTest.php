<?php

namespace Tests\Feature;

use App\Http\Middleware\RequestTracingMiddleware;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\Warehouse;
use App\Services\InventoryReconciliationService;
use App\Services\StockMovementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

class InventoryReconciliationTest extends TestCase
{
    use RefreshDatabase;

    public function test_zeroed_inventory_without_ledger_entries_matches(): void
    {
        [$organization] = $this->createInventory();

        $service = app(InventoryReconciliationService::class);

        $this->assertSame(1, $service->checkedCount((string) $organization->getKey()));
        $this->assertCount(0, $service->discrepancies((string) $organization->getKey()));
    }

    public function test_reconciliation_matches_ledger_after_stock_lifecycle(): void
    {
        [$organization, , , $inventory] = $this->createInventory();
        $stockMovements = app(StockMovementService::class);
        $organizationId = (string) $organization->getKey();

        $stockMovements->recordReceipt($inventory, 10);
        $stockMovements->recordReservation($inventory, 4, (string) Str::uuid());
        $stockMovements->recordSale($inventory, 2, (string) Str::uuid());

        $service = app(InventoryReconciliationService::class);

        $this->assertSame(1, $service->checkedCount($organizationId));
        $this->assertCount(0, $service->discrepancies($organizationId));
    }

    public function test_command_reports_discrepancies_without_mutating_inventory(): void
    {
        [$organization, , , $inventory] = $this->createInventory();
        $organizationId = (string) $organization->getKey();
        $inventoryId = (string) $inventory->getKey();
        app(StockMovementService::class)->recordReceipt($inventory, 10);
        DB::table('product_warehouses')->where('id', $inventoryId)->increment('available_quantity', 3);

        $this->artisan('inventory:reconcile', [
            '--organization' => $organizationId,
            '--format' => 'json',
        ])
            ->assertExitCode(1)
            ->expectsOutputToContain('"discrepancy_count":1')
            ->expectsOutputToContain('"available":3');

        $this->assertDatabaseHas('product_warehouses', [
            'id' => $inventoryId,
            'available_quantity' => 13,
        ]);
    }

    public function test_report_is_tenant_scoped_and_includes_request_id(): void
    {
        [$organization, , , $inventory] = $this->createInventory();
        [$otherOrganization, , , $otherInventory] = $this->createInventory();
        $organizationId = (string) $organization->getKey();
        $inventoryId = (string) $inventory->getKey();
        $otherInventoryId = (string) $otherInventory->getKey();
        app(StockMovementService::class)->recordReceipt($inventory, 10);
        app(StockMovementService::class)->recordReceipt($otherInventory, 10);
        DB::table('product_warehouses')->where('id', $inventoryId)->increment('available_quantity', 1);
        DB::table('product_warehouses')->where('id', $otherInventoryId)->increment('available_quantity', 5);

        $requestId = (string) Str::uuid();
        $response = $this->getJson(
            '/api/v1/reconciliation/report?organization_id='.$organizationId,
            [
                'X-Request-ID' => $requestId,
                'X-Organization-Id' => $organizationId,
            ]
        );

        $response->assertOk()
            ->assertHeader('X-Request-ID', $requestId)
            ->assertJsonPath('success', true)
            ->assertJsonPath('meta.tenant_id', $organizationId)
            ->assertJsonPath('meta.checked_count', 1)
            ->assertJsonPath('meta.discrepancy_count', 1)
            ->assertJsonPath('data.0.difference.available', 1);

        $this->assertNotSame(
            (string) $otherOrganization->getKey(),
            $response->json('data.0.organization_id')
        );
    }

    public function test_invalid_request_id_is_replaced_with_a_generated_uuid(): void
    {
        $request = Request::create('/api/v1/health', 'GET', [], [], [], [
            'HTTP_X_REQUEST_ID' => 'not-a-uuid',
        ]);
        $response = app(RequestTracingMiddleware::class)
            ->handle($request, fn () => response()->noContent());

        $this->assertTrue(Str::isUuid($response->headers->get('X-Request-ID')));
    }

    public function test_request_tracing_sets_and_clears_log_context(): void
    {
        $requestId = (string) Str::uuid();
        $tenantId = (string) Str::uuid();
        $context = [
            'request_id' => $requestId,
            'tenant_id' => $tenantId,
            'order_id' => null,
        ];

        Log::shouldReceive('withContext')->once()->with($context);
        Log::shouldReceive('withoutContext')->once()->with(array_keys($context));

        $request = Request::create('/api/v1/health', 'GET', [], [], [], [
            'HTTP_X_REQUEST_ID' => $requestId,
            'HTTP_X_ORGANIZATION_ID' => $tenantId,
        ]);
        $response = app(RequestTracingMiddleware::class)
            ->handle($request, fn () => response()->noContent());

        $this->assertSame($requestId, $response->headers->get('X-Request-ID'));
    }

    /**
     * @return array{Organization, Product, Warehouse, ProductWarehouse}
     */
    private function createInventory(): array
    {
        $organization = Organization::create([
            'name' => 'Reconciliation Test Organization',
            'slug' => 'reconciliation-test-'.Str::lower(Str::random(8)),
        ]);
        $organizationId = (string) $organization->getKey();
        $product = Product::create([
            'organization_id' => $organizationId,
            'sku' => 'RECON-'.Str::upper(Str::random(8)),
            'name' => 'Reconciliation Test Product',
            'price_minor_units' => 1000,
            'currency' => 'USD',
        ]);
        $productId = (string) $product->getKey();
        $warehouse = Warehouse::create([
            'organization_id' => $organizationId,
            'name' => 'Reconciliation Test Warehouse',
            'code' => 'REC-'.Str::upper(Str::random(6)),
        ]);
        $warehouseId = (string) $warehouse->getKey();
        $inventory = ProductWarehouse::create([
            'organization_id' => $organizationId,
            'product_id' => $productId,
            'warehouse_id' => $warehouseId,
            'available_quantity' => 0,
            'reserved_quantity' => 0,
            'sold_quantity' => 0,
        ]);

        return [$organization, $product, $warehouse, $inventory];
    }
}
