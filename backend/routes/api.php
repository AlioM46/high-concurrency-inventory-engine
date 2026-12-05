<?php

use App\Http\Controllers\Api\V1\HealthCheckController;
use App\Http\Controllers\Api\V1\InventoryController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\OrderPaymentController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\ReconciliationController;
use App\Http\Controllers\Api\V1\ReservationController;
use App\Http\Controllers\Api\V1\StripeWebhookController;
use App\Http\Controllers\Api\V1\WarehouseController;
use App\Http\Middleware\RequestTracingMiddleware;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware(RequestTracingMiddleware::class)->group(function () {
    // Phase 2 Health Check
    Route::get('/health', HealthCheckController::class);

    // Step 2: Catalog & Inventory Read APIs
    Route::get('/products', [ProductController::class, 'index']);
    Route::get('/products/{id}', [ProductController::class, 'show']);

    Route::get('/warehouses', [WarehouseController::class, 'index']);
    Route::get('/warehouses/{id}', [WarehouseController::class, 'show']);

    Route::get('/inventory', [InventoryController::class, 'index']);
    Route::get('/inventory/product/{productId}', [InventoryController::class, 'showByProduct']);
    Route::post('/inventory/adjustments', [InventoryController::class, 'adjust'])->middleware('idempotent');
    Route::get('/reconciliation/report', ReconciliationController::class);

    // Step 5: Reservation Endpoints
    Route::post('/reservations/pessimistic', [ReservationController::class, 'storePessimistic'])->middleware('idempotent');
    Route::post('/reservations/atomic', [ReservationController::class, 'storeAtomic'])->middleware('idempotent');
    Route::get('/reservations/{id}', [ReservationController::class, 'show']);

    // Phase 4: Order Lifecycle & Payments
    Route::post('/orders', [OrderController::class, 'store'])->middleware('idempotent');
    Route::get('/orders/{id}', [OrderController::class, 'show']);
    Route::post('/orders/{id}/cancel', [OrderController::class, 'cancel'])->middleware('idempotent');
    Route::post('/orders/{id}/payments/stripe-intent', [OrderPaymentController::class, 'createStripeIntent'])->middleware('idempotent');
    Route::post('/webhooks/stripe', [StripeWebhookController::class, 'handle']);
});
