<?php

namespace App\Services\Payment;

use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentWebhookEvent;
use App\Models\Reservation;
use App\Services\StockMovementService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class StripeWebhookProcessor
{
    public function __construct(
        protected StockMovementService $stockMovementService,
        protected StripePaymentService $stripePaymentService
    ) {}

    // =============================================================================================
    // 1. نقطة الدخول الرئيسية: منع التكرار وتوجيه الأحداث (Ingestion, Deduplication & Routing)
    // =============================================================================================

    /**
     * Ingest and process a verified Stripe webhook event with idempotent deduplication and Atomic CAS guards.
     *
     * @param array<string, mixed> $event The decoded Stripe event payload
     * @return array{
     *     status: string,
     *     event_id: string,
     *     event_type: string,
     *     is_duplicate: bool,
     *     webhook_event_id: string,
     *     order_id?: string,
     *     order_number?: string,
     *     payment_id?: string|null,
     *     requires_refund?: bool
     * }
     */
    public function process(array $event): array
    {
        $eventId = (string) ($event['id'] ?? '');
        $eventType = (string) ($event['type'] ?? 'unknown');

        if (empty($eventId)) {
            throw new \InvalidArgumentException('Webhook event missing required "id" field.');
        }

        // -----------------------------------------------------------------------------------------
        // [الخطوة 1: الفحص السريع لمنع التكرار - Fast-Path Deduplication]
        // -----------------------------------------------------------------------------------------
        // إذا كان هذا الإشعار قد عولج مسبقاً، نتوقف فوراً ونرد بـ 200 OK دون فتح أي Transaction
        // أو إرهاق قاعدة البيانات، مما يوفر موارد المعالج والاتصالات في أوقات الضغط.
        // -----------------------------------------------------------------------------------------
        $existingEvent = PaymentWebhookEvent::where('event_id', $eventId)
            ->where('provider', 'STRIPE')
            ->first();

        if ($existingEvent) {
            Log::info("Stripe Webhook [{$eventId}] already exists with status '{$existingEvent->processing_status}'. Skipping duplicate execution.");

            return [
                'status' => $existingEvent->processing_status === PaymentWebhookEvent::STATUS_PROCESSED
                    ? 'duplicate_ignored'
                    : 'already_received',
                'event_id' => $eventId,
                'event_type' => $eventType,
                'is_duplicate' => true,
                'webhook_event_id' => $existingEvent->id,
            ];
        }

        // -----------------------------------------------------------------------------------------
        // [الخطوة 2: التسجيل داخل DB::transaction مع اصطياد سباق التزامن]
        // -----------------------------------------------------------------------------------------
        // [تنبيه مهم - لماذا try/catch هنا داخل DB::transaction؟]:
        // قد يتوهم البعض أن الفحص السريع في الخطوة 1 يكفي، لكن ماذا لو أرسلت Stripe نسختين من
        // نفس الإشعار في نفس الميكروثانية واجتازتا الفحص السريع معاً قبل أن تكتب أي منهما؟
        // هنا يتدخل قيد قاعدة البيانات UNIQUE(provider, event_id) ويرفض النسخة الثانية برمي QueryException.
        // نلتقط هذا الاستثناء داخل catch لكي لا ينهار الطلب بـ 500، بل نُرجع 200 OK (duplicate_ignored).
        // -----------------------------------------------------------------------------------------
        return DB::transaction(function () use ($event, $eventId, $eventType) {
            try {
                $webhookRecord = PaymentWebhookEvent::create([
                    'provider' => 'STRIPE',
                    'event_id' => $eventId,
                    'event_type' => $eventType,
                    'payload' => $event,
                    'processing_status' => PaymentWebhookEvent::STATUS_PENDING,
                ]);
            } catch (QueryException $e) {
                Log::warning("Stripe Webhook [{$eventId}] hit unique constraint race. Resolving idempotently.");
                $concurrentEvent = PaymentWebhookEvent::where('event_id', $eventId)
                    ->where('provider', 'STRIPE')
                    ->firstOrFail();

                return [
                    'status' => 'duplicate_ignored',
                    'event_id' => $eventId,
                    'event_type' => $eventType,
                    'is_duplicate' => true,
                    'webhook_event_id' => $concurrentEvent->id,
                ];
            }

            // -------------------------------------------------------------------------------------
            // [الخطوة 3: توجيه الحدث إلى معالجه المتخصص وفق نوعه]
            // -------------------------------------------------------------------------------------
            return match ($eventType) {
                'payment_intent.succeeded' => $this->handlePaymentIntentSucceeded($event, $webhookRecord),
                'payment_intent.payment_failed' => $this->handlePaymentIntentFailed($event, $webhookRecord),
                'charge.refunded' => $this->handleChargeRefunded($event, $webhookRecord),
                default => $this->handleUnsupportedEvent($webhookRecord),
            };
        });
    }

    // =============================================================================================
    // 2. معالجات أحداث Stripe (Stripe Event Handlers)
    // =============================================================================================

    /**
     * [الحدث الأول: payment_intent.succeeded — نجاح سحب المبلغ من بطاقة العميل]
     *
     * متى ترسله Stripe؟
     * فور نجاح البنك في خصم المبلغ من بطاقة العميل (بعد إدخال كود 3DS/OTP أو الدفع المباشر).
     *
     * [المهمة 4.5: صمام أمان سباق الدفع ضد انتهاء الصلاحية - The Fatal Expiry vs Payment Race]
     * 1. العميل حجز المنتج (مهلة 10 دقائق) وتأخر في صفحة البنك.
     * 2. انتهت المهلة فألغى ExpireReservationJob الحجز وأعاد القطعة للمتاح واشتراها عميل آخر.
     * 3. بعد ذلك بثوانٍ أتم العميل الأول الدفع ووصلنا هذا الـ Webhook!
     *
     * كيف يحل هذا التابع السباق؟ (Atomic CAS Guard):
     * - نقفل الطلب والحجز بـ lockForUpdate() لمنع أي Job خلفي من تعديل الحجز أثناء فحصه.
     * - [المسار السعيد]: الحجز ما زال ACTIVE -> نحول الطلب PAID والحجز CONFIRMED وننقل المخزون لـ SOLD.
     * - [مسار السباق المتأخر]: الحجز أصبح EXPIRED/RELEASED -> ممنوع لمس المخزون! نحول الطلب EXPIRED
     *   ونطلق الاسترداد التلقائي فوراً (المهمة 4.6).
     */
    protected function handlePaymentIntentSucceeded(array $event, PaymentWebhookEvent $webhookRecord): array
    {
        $intent = $event['data']['object'] ?? [];
        $intentId = (string) ($intent['id'] ?? '');
        $orderId = (string) ($intent['metadata']['order_id'] ?? '');

        $payment = $this->findPaymentForIntent($intentId, $orderId);
        $targetOrderId = $orderId ?: $payment?->order_id;

        if (empty($targetOrderId)) {
            return $this->markWebhookFailed(
                $webhookRecord,
                'failed_missing_order',
                "No order associated with payment_intent [{$intentId}]."
            );
        }

        // [تنبيه مهم - لماذا lockForUpdate() هنا؟]:
        // وضع القفل الحصري على الطلب ثم الحجز يمنع حدوث سباق لحظي بين هذا الـ Webhook وبين
        // ExpireReservationJob الذي قد يحاول تحويل نفس الحجز إلى EXPIRED في نفس الميلي ثانية.
        $order = Order::where('id', $targetOrderId)->lockForUpdate()->first();

        if (! $order) {
            return $this->markWebhookFailed(
                $webhookRecord,
                'failed_order_not_found',
                "Order [{$targetOrderId}] not found."
            );
        }

        $reservation = Reservation::with('items')
            ->where('id', $order->reservation_id)
            ->lockForUpdate()
            ->first();

        // فحص التكرار على مستوى الطلب (Idempotency): لو كان مدفوعاً بالفعل، لا نخصم المخزون مرة أخرى
        if ($order->status === Order::STATUS_PAID) {
            Log::info("Stripe Webhook: Order [{$order->order_number}] is already PAID. Skipping duplicate sale commitment.");

            if ($payment && $payment->status !== Payment::STATUS_SUCCEEDED) {
                $payment->update(['status' => Payment::STATUS_SUCCEEDED]);
            }

            $this->markWebhookProcessed($webhookRecord);

            return [
                'status' => 'already_paid',
                'event_id' => $webhookRecord->event_id,
                'event_type' => $webhookRecord->event_type,
                'is_duplicate' => false,
                'webhook_event_id' => $webhookRecord->id,
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'requires_refund' => false,
            ];
        }

        // -----------------------------------------------------------------------------------------
        // [المسار السعيد - Happy Path]: الحجز ما زال ACTIVE -> نؤكد البيع ونخصم المخزون
        // -----------------------------------------------------------------------------------------
        if ($reservation && $reservation->status === Reservation::STATUS_ACTIVE) {
            $order->status = Order::STATUS_PAID;
            $order->paid_at = now();
            $order->save();

            $reservation->status = Reservation::STATUS_CONFIRMED;
            $reservation->confirmed_at = now();
            $reservation->save();

            if ($payment) {
                $payment->status = Payment::STATUS_SUCCEEDED;
                $payment->provider_payment_intent_id = $intentId;
                $payment->save();
            }

            // ترحيل حركة المخزون في السجل المالي للقيد المزدوج (reserved -> sold)
            foreach ($reservation->items as $item) {
                $this->stockMovementService->recordSale(
                    productWarehouse: $item->product_warehouse_id,
                    quantity: $item->quantity,
                    orderId: $order->id,
                    actor: 'stripe_webhook'
                );
            }

            $this->markWebhookProcessed($webhookRecord);
            Log::info("Order [{$order->order_number}] successfully paid and stock committed to SOLD in ledger.");

            return [
                'status' => 'paid_and_confirmed',
                'event_id' => $webhookRecord->event_id,
                'event_type' => $webhookRecord->event_type,
                'is_duplicate' => false,
                'webhook_event_id' => $webhookRecord->id,
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'requires_refund' => false,
            ];
        }

        // -----------------------------------------------------------------------------------------
        // [مسار السباق المتأخر - Late Payment Race]: الحجز انتهى مسبقاً -> ممنوع لمس المخزون + Refund
        // -----------------------------------------------------------------------------------------
        Log::warning("Late payment race condition: Payment succeeded for EXPIRED/RELEASED reservation [{$reservation?->id}] on Order [{$order->order_number}]. Inventory untouched; refund required.");

        $order->status = Order::STATUS_EXPIRED;
        $order->save();

        if ($payment) {
            $payment->status = Payment::STATUS_PENDING;
            $payment->failure_reason = 'PAYMENT_SUCCEEDED_AFTER_RESERVATION_EXPIRED';
            $payment->save();

            $this->triggerAutomatedRefund($payment, $order);
        }

        $this->markWebhookProcessed(
            $webhookRecord,
            'Payment received after reservation expired. Initiating refund flow.'
        );

        return [
            'status' => 'expired_late_payment',
            'event_id' => $webhookRecord->event_id,
            'event_type' => $webhookRecord->event_type,
            'is_duplicate' => false,
            'webhook_event_id' => $webhookRecord->id,
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'requires_refund' => true,
        ];
    }

    /**
     * [الحدث الثاني: payment_intent.payment_failed — فشل محاولة الدفع]
     *
     * متى ترسله Stripe؟
     * عندما يرفض البنك البطاقة (رصيد غير كافٍ، بطاقة منتهية، فشل التحقق 3DS، أو اشتباه احتيال).
     *
     * ماذا يفعل المعالج؟
     * - يحدّث سجل الدفعة إلى FAILED ويسجل سبب الفشل القادم من البنك.
     * - يحوّل الطلب إلى PAYMENT_FAILED فقط إذا كان ما زال PENDING_PAYMENT.
     *   [تنبيه مهم]: هذا الشرط يمنع إشعار فشل متأخر من تخريب طلب تحوّل بالفعل إلى PAID أو EXPIRED!
     * - لا يحذف الحجز هنا (إلا إذا انتهت مهلة الـ 10 دقائق)، حتى يتمكن العميل من المحاولة ببطاقة أخرى.
     */
    protected function handlePaymentIntentFailed(array $event, PaymentWebhookEvent $webhookRecord): array
    {
        $intent = $event['data']['object'] ?? [];
        $intentId = (string) ($intent['id'] ?? '');
        $orderId = (string) ($intent['metadata']['order_id'] ?? '');
        $failureMessage = $intent['last_payment_error']['message'] ?? 'Payment failed on Stripe';

        $payment = Payment::where('provider_payment_intent_id', $intentId)->first();
        $targetOrderId = $orderId ?: $payment?->order_id;

        if ($payment) {
            $payment->status = Payment::STATUS_FAILED;
            $payment->failure_reason = $failureMessage;
            $payment->save();
        }

        if ($targetOrderId) {
            $order = Order::find($targetOrderId);
            if ($order && $order->status === Order::STATUS_PENDING_PAYMENT) {
                $order->status = Order::STATUS_PAYMENT_FAILED;
                $order->save();
            }
        }

        $this->markWebhookProcessed($webhookRecord);

        return [
            'status' => 'payment_failed',
            'event_id' => $webhookRecord->event_id,
            'event_type' => $webhookRecord->event_type,
            'is_duplicate' => false,
            'webhook_event_id' => $webhookRecord->id,
            'requires_refund' => false,
        ];
    }

    /**
     * [الحدث الثالث: charge.refunded — تأكيد إرجاع الأموال من طرف Stripe]
     *
     * =========================================================================================
     * [لماذا لدينا دالتان للـ Refund؟ المزامنة ثنائية الاتجاه (Two-Way Sync)]
     * =========================================================================================
     * 1. StripePaymentService::refundPayment() [صادر - Outgoing Action]:
     *    نحن من يستدعيها فوراً من كودنا (كما في مسار الدفع المتأخر أعلاه) لطلب الإرجاع من Stripe
     *    وتحديث جدول payments مباشرة إلى REFUNDED دون انتظار الـ Webhook.
     * 2. handleChargeRefunded() [وارد - Incoming Listener] (هذه الدالة):
     *    لا ترسل طلباً لـ Stripe، بل تستقبل إشعار Stripe بعد إتمام أي عملية Refund للأسباب التالية:
     *    - لو قام موظف الدعم بعمل Refund يدوي من لوحة تحكم Stripe Dashboard (فالكود الأول لم يُستدعَ!).
     *    - لو انقطعت الشبكة بعد نجاح طلب الـ Refund في Stripe وقبل وصول الرد لسيرفرنا.
     *    - في طرق الدفع غير الفورية التي يكون فيها الإرجاع Pending ثم يكتمل لاحقاً.
     *
     * [تنبيه مهم - لماذا نستخدم `??` و `?:` عند التحديث هنا؟]:
     * إذا كان الاسترداد تم تلقائياً عبر refundPayment()، فستكون قد سجّلت مسبقاً وقت الإرجاع
     * ورقم العملية (re_...). استخدام `$payment->refunded_at ?? now()` و `$payment->failure_reason ?: ...`
     * يمنع هذا الـ Webhook من مسح أو استبدال البيانات الدقيقة التي سجلناها مسبقاً!
     * =========================================================================================
     */
    protected function handleChargeRefunded(array $event, PaymentWebhookEvent $webhookRecord): array
    {
        $charge = $event['data']['object'] ?? [];
        $paymentIntentId = (string) ($charge['payment_intent'] ?? '');
        $paymentId = (string) ($charge['metadata']['payment_id'] ?? '');

        $payment = null;
        if ($paymentIntentId) {
            $payment = Payment::where('provider_payment_intent_id', $paymentIntentId)->first();
        }

        if (! $payment && $paymentId) {
            $payment = Payment::find($paymentId);
        }

        if ($payment) {
            $payment->update([
                'status' => Payment::STATUS_REFUNDED,
                'refunded_at' => $payment->refunded_at ?? now(),
                'failure_reason' => $payment->failure_reason ?: 'Refund confirmed via Stripe charge.refunded webhook event.',
            ]);

            Log::info("Stripe Webhook: Charge refund confirmed for Payment [{$payment->id}], Order [{$payment->order_id}].");
        } else {
            Log::warning("Stripe Webhook [{$webhookRecord->event_id}]: charge.refunded received but no matching payment found.", [
                'payment_intent' => $paymentIntentId,
                'payment_id' => $paymentId,
            ]);
        }

        $this->markWebhookProcessed($webhookRecord);

        return [
            'status' => 'charge_refunded',
            'event_id' => $webhookRecord->event_id,
            'event_type' => $webhookRecord->event_type,
            'is_duplicate' => false,
            'webhook_event_id' => $webhookRecord->id,
            'payment_id' => $payment?->id,
            'requires_refund' => false,
        ];
    }

    /**
     * [أحداث أخرى غير مدعومة حالياً - مثل: payment_intent.created أو customer.updated]
     *
     * نؤرشفها بحالة IGNORED ونرد لـ Stripe بـ 200 OK حتى لا تعتبر Stripe أن السيرفر معطل
     * وتستمر في إعادة إرسالها بلا فائدة.
     */
    protected function handleUnsupportedEvent(PaymentWebhookEvent $webhookRecord): array
    {
        $webhookRecord->update([
            'processing_status' => PaymentWebhookEvent::STATUS_IGNORED,
            'processed_at' => now(),
        ]);

        Log::info("Stripe Webhook [{$webhookRecord->event_id}] type '{$webhookRecord->event_type}' is unsupported; marked as IGNORED.");

        return [
            'status' => 'ignored',
            'event_id' => $webhookRecord->event_id,
            'event_type' => $webhookRecord->event_type,
            'is_duplicate' => false,
            'webhook_event_id' => $webhookRecord->id,
            'requires_refund' => false,
        ];
    }

    // =============================================================================================
    // 3. دوال مساعدة داخلية (Internal Helpers)
    // =============================================================================================

    /**
     * إطلاق الاسترداد التلقائي مع عزل الفشل الشبكي عن معاملة قاعدة البيانات.
     *
     * [تنبيه مهم - لماذا يوجد try/catch هنا داخل DB::transaction؟]:
     * نحن الآن داخل DB::transaction بدأت في process().
     * لو تعطل سيرفر Stripe لحظياً وألقى refundPayment() استثناءً دون try/catch:
     * 1. ستنفذ Laravel أمر ROLLBACK كامل على المعاملة!
     * 2. سيُمحى سجل Webhook وتُلغى حالة Order::STATUS_EXPIRED!
     * 3. سيرى Stripe خطأ 500 فيعيد إرسال نفس الـ Webhook عشرات المرات!
     * بوجود try/catch هنا: يُحفظ الطلب كـ EXPIRED بأمان، ويُحمى المخزون، ونسجل Log::critical
     * للتنبيه وإعادة المحاولة لاحقاً دون إفساد المعاملة المحلية.
     */
    protected function triggerAutomatedRefund(Payment $payment, Order $order): void
    {
        try {
            $refundResult = $this->stripePaymentService->refundPayment(
                payment: $payment,
                reason: 'Payment succeeded after reservation expired. Product returned to inventory.',
                metadata: [
                    'order_number' => $order->order_number,
                    'reservation_id' => (string) $order->reservation_id,
                    'trigger' => 'automated_late_payment_refund',
                ]
            );
            Log::info("Automated refund issued for Order [{$order->order_number}], Refund ID [{$refundResult['refund_id']}].");
        } catch (\Throwable $e) {
            Log::critical("Automated refund failed for Payment [{$payment->id}], Order [{$order->order_number}]: {$e->getMessage()}", [
                'payment_id' => $payment->id,
                'order_id' => $order->id,
                'exception' => $e,
            ]);
        }
    }

    /**
     * Find the local Payment record matching a Stripe PaymentIntent ID or fallback order ID.
     */
    protected function findPaymentForIntent(string $intentId, string $orderId): ?Payment
    {
        $payment = Payment::where('provider_payment_intent_id', $intentId)->first();

        if (! $payment && ! empty($orderId)) {
            $payment = Payment::where('order_id', $orderId)
                ->where('provider', 'STRIPE')
                ->where('status', Payment::STATUS_PENDING)
                ->first();
        }

        return $payment;
    }

    /**
     * Mark a webhook event record as PROCESSED with optional audit note.
     */
    protected function markWebhookProcessed(PaymentWebhookEvent $webhookRecord, ?string $note = null): void
    {
        $attributes = [
            'processing_status' => PaymentWebhookEvent::STATUS_PROCESSED,
            'processed_at' => now(),
        ];

        if ($note !== null) {
            $attributes['error_message'] = $note;
        }

        $webhookRecord->update($attributes);
    }

    /**
     * Mark a webhook event record as FAILED and build the standardized error response.
     */
    protected function markWebhookFailed(
        PaymentWebhookEvent $webhookRecord,
        string $status,
        string $errorMessage
    ): array {
        Log::error("Stripe Webhook [{$webhookRecord->event_id}]: {$errorMessage}");

        $webhookRecord->update([
            'processing_status' => PaymentWebhookEvent::STATUS_FAILED,
            'error_message' => $errorMessage,
            'processed_at' => now(),
        ]);

        return [
            'status' => $status,
            'event_id' => $webhookRecord->event_id,
            'event_type' => $webhookRecord->event_type,
            'is_duplicate' => false,
            'webhook_event_id' => $webhookRecord->id,
        ];
    }
}
