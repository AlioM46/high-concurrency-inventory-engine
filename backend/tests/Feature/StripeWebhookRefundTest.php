<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductWarehouse;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Warehouse;
use App\Services\Payment\StripeWebhookSignatureVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class StripeWebhookRefundTest extends TestCase
{
    use RefreshDatabase;

    private string $webhookSecret = 'whsec_test_secret_for_automated_testing_12345';
    private StripeWebhookSignatureVerifier $verifier;
    private Organization $organization;
    private Warehouse $warehouse;
    private Product $product;
    private ProductWarehouse $productWarehouse;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.stripe.webhook_secret' => $this->webhookSecret,
            'services.stripe.secret' => 'sk_test_mock_secret_key',
        ]);

        $this->verifier = app(StripeWebhookSignatureVerifier::class);

        $this->organization = Organization::create([
            'name' => 'Refund Test Org',
            'slug' => 'refund-test-org',
            'is_active' => true,
        ]);

        $this->warehouse = Warehouse::create([
            'organization_id' => $this->organization->id,
            'name' => 'Refund Test Warehouse',
            'code' => 'RTW-01',
            'is_active' => true,
        ]);

        $this->product = Product::create([
            'organization_id' => $this->organization->id,
            'sku' => 'SKU-REFUND-001',
            'name' => 'High End Flagship Phone',
            'price_minor_units' => 120000,
            'currency' => 'USD',
            'is_active' => true,
        ]);

        $this->productWarehouse = ProductWarehouse::create([
            'organization_id' => $this->organization->id,
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouse->id,
            'available_quantity' => 10,
            'reserved_quantity' => 0,
            'sold_quantity' => 0,
        ]);
    }

    public function test_automatically_triggers_stripe_refund_when_payment_succeeds_for_expired_reservation(): void
    {
        Http::fake([
            'https://api.stripe.com/v1/refunds' => Http::response([
                'id' => 're_test_mock_refund_998877',
                'amount' => 120000,
                'currency' => 'usd',
                'status' => 'succeeded',
                'payment_intent' => 'pi_test_late_intent_001',
            ], 200),
        ]);

        $reservation = Reservation::create([
            'organization_id' => $this->organization->id,
            'customer_email' => 'ahmed.late@example.com',
            'status' => Reservation::STATUS_EXPIRED,
            'expires_at' => now()->subMinutes(5),
            'released_at' => now()->subMinutes(5),
        ]);

        ReservationItem::create([
            'reservation_id' => $reservation->id,
            'product_warehouse_id' => $this->productWarehouse->id,
            'quantity' => 1,
        ]);

        $order = Order::create([
            'organization_id' => $this->organization->id,
            'reservation_id' => $reservation->id,
            'order_number' => 'ORD-REFUND-001',
            'customer_email' => 'ahmed.late@example.com',
            'total_amount_minor_units' => 120000,
            'currency' => 'USD',
            'status' => Order::STATUS_PENDING_PAYMENT,
        ]);

        $payment = Payment::create([
            'organization_id' => $this->organization->id,
            'order_id' => $order->id,
            'provider' => 'STRIPE',
            'provider_payment_intent_id' => 'pi_test_late_intent_001',
            'amount_minor_units' => 120000,
            'currency' => 'USD',
            'status' => Payment::STATUS_PENDING,
        ]);

        $payloadJson = json_encode([
            'id' => 'evt_test_late_payment_refund_001',
            'type' => 'payment_intent.succeeded',
            'data' => [
                'object' => [
                    'id' => 'pi_test_late_intent_001',
                    'amount' => 120000,
                    'currency' => 'usd',
                    'status' => 'succeeded',
                    'metadata' => [
                        'order_id' => $order->id,
                        'order_number' => $order->order_number,
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $signatureHeader = $this->verifier->generateSignatureHeader($payloadJson, $this->webhookSecret, time());

        $response = $this->call(
            method: 'POST',
            uri: '/api/v1/webhooks/stripe',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_STRIPE_SIGNATURE' => $signatureHeader,
            ],
            content: $payloadJson
        );

        $response->assertStatus(200)
            ->assertJsonPath('data.status', 'expired_late_payment')
            ->assertJsonPath('data.requires_refund', true)
            ->assertJsonPath('data.order_id', $order->id);

        $this->assertEquals(Order::STATUS_EXPIRED, $order->fresh()->status);

        $freshPayment = $payment->fresh();
        $this->assertEquals(Payment::STATUS_REFUNDED, $freshPayment->status);
        $this->assertNotNull($freshPayment->refunded_at);
        $this->assertStringContainsString('re_test_mock_refund_998877', $freshPayment->failure_reason);

        // Zero Overselling invariant: inventory untouched
        $this->productWarehouse->refresh();
        $this->assertEquals(10, $this->productWarehouse->available_quantity);
        $this->assertEquals(0, $this->productWarehouse->reserved_quantity);
        $this->assertEquals(0, $this->productWarehouse->sold_quantity);

        Http::assertSent(function (Request $request) use ($payment) {
            return $request->url() === 'https://api.stripe.com/v1/refunds'
                && $request['payment_intent'] === 'pi_test_late_intent_001'
                && $request->hasHeader('Idempotency-Key', "ref_{$payment->id}_pi_test_late_intent_001");
        });
    }

    public function test_gracefully_handles_stripe_refund_api_failure_without_corrupting_order_or_stock(): void
    {
        Http::fake([
            'https://api.stripe.com/v1/refunds' => Http::response([
                'error' => ['message' => 'Stripe service temporarily unavailable'],
            ], 503),
        ]);

        $reservation = Reservation::create([
            'organization_id' => $this->organization->id,
            'customer_email' => 'ahmed.retry@example.com',
            'status' => Reservation::STATUS_EXPIRED,
            'expires_at' => now()->subMinutes(5),
            'released_at' => now()->subMinutes(5),
        ]);

        $order = Order::create([
            'organization_id' => $this->organization->id,
            'reservation_id' => $reservation->id,
            'order_number' => 'ORD-REFUND-FAIL-001',
            'customer_email' => 'ahmed.retry@example.com',
            'total_amount_minor_units' => 120000,
            'currency' => 'USD',
            'status' => Order::STATUS_PENDING_PAYMENT,
        ]);

        $payment = Payment::create([
            'organization_id' => $this->organization->id,
            'order_id' => $order->id,
            'provider' => 'STRIPE',
            'provider_payment_intent_id' => 'pi_test_refund_fail_001',
            'amount_minor_units' => 120000,
            'currency' => 'USD',
            'status' => Payment::STATUS_PENDING,
        ]);

        $payloadJson = json_encode([
            'id' => 'evt_test_late_payment_refund_fail_001',
            'type' => 'payment_intent.succeeded',
            'data' => [
                'object' => [
                    'id' => 'pi_test_refund_fail_001',
                    'metadata' => ['order_id' => $order->id],
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $signatureHeader = $this->verifier->generateSignatureHeader($payloadJson, $this->webhookSecret, time());

        $response = $this->call(
            method: 'POST',
            uri: '/api/v1/webhooks/stripe',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_STRIPE_SIGNATURE' => $signatureHeader,
            ],
            content: $payloadJson
        );

        $response->assertStatus(200)
            ->assertJsonPath('data.status', 'expired_late_payment')
            ->assertJsonPath('data.requires_refund', true);

        $this->assertEquals(Order::STATUS_EXPIRED, $order->fresh()->status);

        $freshPayment = $payment->fresh();
        $this->assertEquals(Payment::STATUS_PENDING, $freshPayment->status);
        $this->assertEquals('PAYMENT_SUCCEEDED_AFTER_RESERVATION_EXPIRED', $freshPayment->failure_reason);
        $this->assertNull($freshPayment->refunded_at);
    }

    public function test_handles_charge_refunded_webhook_event_correctly(): void
    {
        $reservation = Reservation::create([
            'organization_id' => $this->organization->id,
            'customer_email' => 'customer.refund@example.com',
            'status' => Reservation::STATUS_CONFIRMED,
            'expires_at' => now()->addMinutes(5),
            'confirmed_at' => now(),
        ]);

        $order = Order::create([
            'organization_id' => $this->organization->id,
            'reservation_id' => $reservation->id,
            'order_number' => 'ORD-CHARGE-REFUND-001',
            'customer_email' => 'customer.refund@example.com',
            'total_amount_minor_units' => 50000,
            'currency' => 'USD',
            'status' => Order::STATUS_PAID,
        ]);

        $payment = Payment::create([
            'organization_id' => $this->organization->id,
            'order_id' => $order->id,
            'provider' => 'STRIPE',
            'provider_payment_intent_id' => 'pi_test_charge_refund_001',
            'amount_minor_units' => 50000,
            'currency' => 'USD',
            'status' => Payment::STATUS_SUCCEEDED,
        ]);

        $payloadJson = json_encode([
            'id' => 'evt_test_charge_refunded_001',
            'type' => 'charge.refunded',
            'data' => [
                'object' => [
                    'id' => 'ch_test_charge_001',
                    'payment_intent' => 'pi_test_charge_refund_001',
                    'amount_refunded' => 50000,
                    'refunded' => true,
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $signatureHeader = $this->verifier->generateSignatureHeader($payloadJson, $this->webhookSecret, time());

        $response = $this->call(
            method: 'POST',
            uri: '/api/v1/webhooks/stripe',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_STRIPE_SIGNATURE' => $signatureHeader,
            ],
            content: $payloadJson
        );

        $response->assertStatus(200)
            ->assertJsonPath('data.status', 'charge_refunded')
            ->assertJsonPath('data.payment_id', $payment->id);

        $freshPayment = $payment->fresh();
        $this->assertEquals(Payment::STATUS_REFUNDED, $freshPayment->status);
        $this->assertNotNull($freshPayment->refunded_at);
    }
}
