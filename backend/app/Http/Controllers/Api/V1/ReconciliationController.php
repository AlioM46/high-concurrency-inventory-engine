<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Services\InventoryReconciliationService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ReconciliationController extends Controller
{
    use ApiResponse;

    public function __invoke(
        Request $request,
        InventoryReconciliationService $reconciliation
    ): JsonResponse {
        $validated = $request->validate([
            'organization_id' => ['sometimes', 'uuid', Rule::exists(Organization::class, 'id')],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:500'],
        ]);

        $organizationId = $validated['organization_id'] ?? null;
        $perPage = (int) ($validated['per_page'] ?? 100);


        // returns incosistent data.
        // if data looks same (actual = 5 & ledger = 5), this will not include it.
        // only different data will be included in the report.
        $paginator = $reconciliation
            ->discrepancyQuery($organizationId)
            ->paginate($perPage);

        $discrepancies = collect($paginator->items())
            ->map(fn (object $row): array => $reconciliation->formatDiscrepancy($row))
            ->all();

        return $this->successResponse(
            $discrepancies,
            'Inventory reconciliation report generated successfully.',
            meta: [
                'tenant_id' => $organizationId,
                'checked_count' => $reconciliation->checkedCount($organizationId),
                'discrepancy_count' => $paginator->total(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'generated_at' => now()->toIso8601String(),
            ]
        );
    }
}
