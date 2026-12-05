<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class InventoryReconciliationService
{
    public function discrepancyQuery(?string $organizationId = null): Builder
    {
        $ledgerTotals = DB::table('stock_movements')
            ->select('product_warehouse_id')
            ->selectRaw('SUM(available_delta) AS ledger_available')
            ->selectRaw('SUM(reserved_delta) AS ledger_reserved')
            ->selectRaw('SUM(sold_delta) AS ledger_sold')
            ->groupBy('product_warehouse_id');

        return DB::table('product_warehouses as pw')
            ->leftJoinSub($ledgerTotals, 'ledger', 'ledger.product_warehouse_id', '=', 'pw.id')
            ->join('products as p', 'p.id', '=', 'pw.product_id')
            ->join('warehouses as w', 'w.id', '=', 'pw.warehouse_id')
            ->select([
                'pw.id as product_warehouse_id',
                'pw.organization_id',
                'pw.product_id',
                'p.sku as product_sku',
                'p.name as product_name',
                'pw.warehouse_id',
                'w.code as warehouse_code',
                'w.name as warehouse_name',
                'pw.available_quantity as actual_available',
                'pw.reserved_quantity as actual_reserved',
                'pw.sold_quantity as actual_sold',
            ])
            ->selectRaw('COALESCE(ledger.ledger_available, 0) AS ledger_available')
            ->selectRaw('COALESCE(ledger.ledger_reserved, 0) AS ledger_reserved')
            ->selectRaw('COALESCE(ledger.ledger_sold, 0) AS ledger_sold')
            ->when(
                $organizationId !== null,
                fn (Builder $query) => $query->where('pw.organization_id', $organizationId)
            )
            ->where(function (Builder $query): void {
                $query->whereRaw('pw.available_quantity <> COALESCE(ledger.ledger_available, 0)')
                    ->orWhereRaw('pw.reserved_quantity <> COALESCE(ledger.ledger_reserved, 0)')
                    ->orWhereRaw('pw.sold_quantity <> COALESCE(ledger.ledger_sold, 0)');
            })
            ->orderBy('pw.organization_id')
            ->orderBy('pw.id');
    }

    public function checkedCount(?string $organizationId = null): int
    {
        return DB::table('product_warehouses')
            ->when(
                $organizationId !== null,
                fn (Builder $query) => $query->where('organization_id', $organizationId)
            )
            ->count();
    }

    public function discrepancies(?string $organizationId = null): Collection
    {
        return $this->discrepancyQuery($organizationId)
            ->get()
            ->map(fn (object $row): array => $this->formatDiscrepancy($row));
    }

    public function formatDiscrepancy(object $row): array
    {
        $actual = [
            'available' => (int) $row->actual_available,
            'reserved' => (int) $row->actual_reserved,
            'sold' => (int) $row->actual_sold,
        ];
        $ledger = [
            'available' => (int) $row->ledger_available,
            'reserved' => (int) $row->ledger_reserved,
            'sold' => (int) $row->ledger_sold,
        ];

        return [
            'product_warehouse_id' => $row->product_warehouse_id,
            'organization_id' => $row->organization_id,
            'product' => [
                'id' => $row->product_id,
                'sku' => $row->product_sku,
                'name' => $row->product_name,
            ],
            'warehouse' => [
                'id' => $row->warehouse_id,
                'code' => $row->warehouse_code,
                'name' => $row->warehouse_name,
            ],
            'actual' => $actual,
            'ledger' => $ledger,
            'difference' => [
                'available' => $actual['available'] - $ledger['available'],
                'reserved' => $actual['reserved'] - $ledger['reserved'],
                'sold' => $actual['sold'] - $ledger['sold'],
            ],
        ];
    }
}
