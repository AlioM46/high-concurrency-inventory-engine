<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Services\InventoryReconciliationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ReconcileInventory extends Command
{
    protected $signature = 'inventory:reconcile
                            {--organization= : Limit reconciliation to an organization UUID}
                            {--format=table : Output format (table|json)}';

    protected $description = 'Compare inventory counters with the stock movement ledger without changing stock';

    public function handle(InventoryReconciliationService $reconciliation): int
    {
        $organizationId = $this->option('organization') ?: null;
        $format = $this->option('format');

        if (! \in_array($format, ['table', 'json'], true)) {
            $this->error('The --format option must be either "table" or "json".');

            return self::INVALID;
        }

        if ($organizationId !== null && ! Str::isUuid($organizationId)) {
            $this->error('The --organization option must be a valid UUID.');

            return self::INVALID;
        }

        if ($organizationId !== null && ! Organization::whereKey($organizationId)->exists()) {
            $this->error("Organization [{$organizationId}] was not found.");

            return self::INVALID;
        }

        $discrepancies = $reconciliation->discrepancies($organizationId);

        $checkedCount = $reconciliation->checkedCount($organizationId);

        $discrepancyCount = $discrepancies->count();

        Log::info('Inventory reconciliation completed', [
            'tenant_id' => $organizationId,
            'checked_count' => $checkedCount,
            'discrepancy_count' => $discrepancyCount,
        ]);

        if ($format === 'json') {
            $this->line(json_encode([
                'success' => $discrepancyCount === 0,
                'tenant_id' => $organizationId,
                'checked_count' => $checkedCount,
                'discrepancy_count' => $discrepancyCount,
                'discrepancies' => $discrepancies->values()->all(),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        } else {
            $this->info("Checked {$checkedCount} inventory record(s); found {$discrepancyCount} discrepancy(s).");

            if ($discrepancyCount > 0) {
                $this->table(
                    [
                        'Inventory ID',
                        'Tenant ID',
                        'SKU',
                        'Warehouse',
                        'Actual (A/R/S)',
                        'Ledger (A/R/S)',
                    ],
                    $discrepancies->map(fn (array $discrepancy): array => [
                        $discrepancy['product_warehouse_id'],
                        $discrepancy['organization_id'],
                        $discrepancy['product']['sku'],
                        $discrepancy['warehouse']['code'],
                        implode('/', array_values($discrepancy['actual'])),
                        implode('/', array_values($discrepancy['ledger'])),
                    ])->all()
                );
            }
        }

        return $discrepancyCount === 0 ? self::SUCCESS : self::FAILURE;
    }
}
