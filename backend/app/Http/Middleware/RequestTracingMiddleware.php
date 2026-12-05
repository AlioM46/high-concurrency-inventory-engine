<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\OrderPaymentController;
use App\Http\Controllers\Api\V1\ReservationController;
use App\Models\Order;
use App\Models\ProductWarehouse;
use App\Models\Reservation;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class RequestTracingMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $requestId = $request->header('X-Request-ID');
        if (! \is_string($requestId) || ! Str::isUuid($requestId)) {
            $requestId = (string) Str::uuid();
        }

        $orderId = $request->input('order_id')
            ?? $request->input('data.object.metadata.order_id');
        $action = $request->route()?->getActionName();

        if (
            ! $orderId
            && \is_string($action)
            && (\str_starts_with($action, OrderController::class.'@')
                || \str_starts_with($action, OrderPaymentController::class.'@'))
        ) {
            $orderId = $request->route('id');
        }

        $orderId = \is_string($orderId) && Str::isUuid($orderId) ? $orderId : null;
        $tenantId = $this->resolveTenantId($request, $orderId);
        $context = [
            'request_id' => $requestId,
            'tenant_id' => $tenantId,
            'order_id' => $orderId,
        ];

        $request->attributes->set('request_id', $requestId);
        $request->attributes->set('tenant_id', $tenantId);
        $request->attributes->set('order_id', $orderId);

        Log::withContext($context);

        try {
            $response = $next($request);
            $response->headers->set('X-Request-ID', $requestId);

            return $response;
        } finally {
            Log::withoutContext(array_keys($context));
        }
    }

    private function resolveTenantId(Request $request, ?string $orderId): ?string
    {
        if ($orderId !== null) {
            $tenantId = Order::whereKey($orderId)->value('organization_id');
            if (\is_string($tenantId) && Str::isUuid($tenantId)) {
                return $tenantId;
            }
        }

        $tenantId = $request->user()?->getAttribute('organization_id')
            ?? $request->header('X-Organization-Id')
            ?? $request->input('organization_id');

        if (\is_string($tenantId) && Str::isUuid($tenantId)) {
            return $tenantId;
        }

        $reservationId = $request->input('reservation_id');
        if (! $reservationId && \str_starts_with(
            (string) $request->route()?->getActionName(),
            ReservationController::class.'@'
        )) {
            $reservationId = $request->route('id');
        }

        if (\is_string($reservationId) && Str::isUuid($reservationId)) {
            $tenantId = Reservation::whereKey($reservationId)->value('organization_id');
            if (\is_string($tenantId) && Str::isUuid($tenantId)) {
                return $tenantId;
            }
        }

        $productWarehouseId = $request->input('product_warehouse_id')
            ?? $request->input('items.0.product_warehouse_id');

        if (\is_string($productWarehouseId) && Str::isUuid($productWarehouseId)) {
            $tenantId = ProductWarehouse::whereKey($productWarehouseId)->value('organization_id');
            if (\is_string($tenantId) && Str::isUuid($tenantId)) {
                return $tenantId;
            }
        }

        return null;
    }
}
