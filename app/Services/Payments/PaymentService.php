<?php

namespace App\Services\Payments;

use App\Exceptions\SaveraApiException;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentStatusHistory;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Money;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Payment lifecycle tied to orders (commerce slice).
 *
 * State machine (payments.status):
 *   pending -> paid | failed | cancelled
 *   paid    -> refunded
 *   failed / cancelled / refunded are terminal for that attempt; a new
 *   attempt is a new intent, never a resurrection of the old row.
 *
 * Rules that keep money honest:
 * - An intent requires a FINAL order total (grand_total non-null, i.e.
 *   shipping known). While shipping is unknown there is no amount to
 *   collect, so intent creation is refused rather than recording a
 *   provisional sum (same rule the callback amount check enforces).
 * - Intent creation is idempotent, scoped by provider (checkout-wiring
 *   slice, migration 000013): the key namespace is (provider,
 *   idempotency_key) — the same scoping provider_reference and
 *   payment_events already use — because each provider/client
 *   integration generates keys independently, so the same key string
 *   under a different provider is a different key and must not collide.
 *   Within one provider, same key + same order/method returns the
 *   original payment and same key + a different payload (another
 *   order) is a 409; that conflict detection is why the scope is
 *   provider+key and not order+provider+key (order-scoping would
 *   silently allow key reuse across orders). An existing pending
 *   intent for the same method is returned instead of duplicated.
 * - Status changes after creation are admin-only (actor must be an
 *   admin user; staff/customers/guests are refused here in the service,
 *   not just in the controller, so no future caller can bypass it).
 *   The one non-admin path to 'paid' remains the signed gateway
 *   callback (PaymentCallbackService) once a real provider exists.
 * - Marking paid re-verifies the amount against the order's current
 *   grand_total: if the total changed after the intent (e.g. shipping
 *   confirmed at a different value), the stale intent cannot be paid.
 * - Every transition writes payment_status_history + an audit log row
 *   in the same transaction, under row locks with a conditional status
 *   update (OrderStateMachine pattern), so concurrent transitions
 *   cannot both win.
 * - orders.payment_status is synced from the payment outcome and never
 *   claims 'paid' without a paid payment (or the signed callback).
 */
class PaymentService
{
    public const TRANSITIONS = [
        'pending' => ['paid', 'failed', 'cancelled'],
        'paid' => ['refunded'],
        'failed' => [],
        'cancelled' => [],
        'refunded' => [],
    ];

    public function __construct(private PaymentDriverRegistry $drivers) {}

    /**
     * The one availability gate for a payment-method selection, shared
     * by intent creation and checkout confirm so the two can never
     * drift: the method must resolve to a registered driver (a
     * client-supplied string cannot invent a provider) and that driver
     * must currently be available per its recorded settings (COD/manual
     * placeholders stay unavailable until operations enable them;
     * manual additionally needs recorded instructions).
     */
    public function assertMethodAvailable(string $method): PaymentDriver
    {
        $driver = $this->drivers->driver($method);
        if ($driver === null) {
            throw new SaveraApiException(
                'PAYMENT_METHOD_UNKNOWN',
                'طريقة الدفع دي مش متاحة.',
                422,
                ['method' => $method]
            );
        }
        if (! $driver->isAvailable()) {
            throw new SaveraApiException(
                'PAYMENT_METHOD_UNAVAILABLE',
                $driver->unavailableReasonAr() ?? 'طريقة الدفع دي لسه ما اتفعّلتش.',
                422,
                ['method' => $method]
            );
        }

        return $driver;
    }

    /**
     * Create (or idempotently return) a payment intent for an order.
     * $actor is the requesting user when logged in, null for a guest who
     * already passed the order owner/phone check in the controller.
     */
    public function createIntent(
        Order $order,
        string $method,
        ?User $actor = null,
        ?string $idempotencyKey = null,
    ): Payment {
        $this->assertMethodAvailable($method);

        try {
            return $this->createIntentInTransaction($order, $method, $actor, $idempotencyKey);
        } catch (QueryException $e) {
            // Concurrent intent with the same (provider, key) won the
            // race: return its payment instead of erroring, mirroring
            // CheckoutService. A unique violation with no scoped payment
            // is rethrown, never masked as someone else's payment.
            if ($idempotencyKey !== null && $idempotencyKey !== ''
                && $this->isUniqueViolation($e)) {
                $existing = $this->findByProviderIdempotencyKey($method, $idempotencyKey);
                if ($existing !== null) {
                    return $this->assertSameIntentPayload($existing, $order, $method);
                }
            }
            throw $e;
        }
    }

    private function createIntentInTransaction(
        Order $order,
        string $method,
        ?User $actor,
        ?string $idempotencyKey,
    ): Payment {
        return DB::transaction(function () use ($order, $method, $actor, $idempotencyKey) {
            if ($idempotencyKey !== null && $idempotencyKey !== '') {
                // Provider-scoped lookup (migration 000013): provider is
                // stored as the driver/method key, so the same key under
                // another provider is invisible here and cannot collide.
                $existing = Payment::query()
                    ->where('provider', $method)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();
                if ($existing !== null) {
                    return $this->assertSameIntentPayload($existing, $order, $method);
                }
            }

            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === 'cancelled') {
                throw new SaveraApiException('ORDER_CANCELLED', 'الطلب ده ملغي ومش هيتقبل دفع.', 422);
            }
            if ($locked->payment_status === 'paid') {
                throw new SaveraApiException('ALREADY_PAID', 'الطلب ده مدفوع بالفعل.', 409);
            }
            if ($locked->grand_total === null) {
                throw new SaveraApiException(
                    'PAYMENT_AMOUNT_NOT_FINAL',
                    'المبلغ النهائي لسه ما اتحددش (الشحن بيتحدد بعد التأكيد)، فالدفع هيتفتح بعد تأكيد الإجمالي.',
                    422
                );
            }

            $pending = Payment::query()
                ->where('order_id', $locked->id)
                ->where('method', $method)
                ->where('status', 'pending')
                ->lockForUpdate()
                ->first();
            if ($pending !== null) {
                if (Money::compare((string) $pending->amount, (string) $locked->grand_total) === 0) {
                    return $pending; // same intent, no duplicate row
                }
                // Total moved since the intent: cancel the stale attempt
                // (history + audit) and fall through to a fresh one.
                $this->applyTransition($pending, $locked, 'cancelled', $actor?->id, 'system',
                    'Order total changed after intent creation.');
            }

            $payment = Payment::query()->create([
                'order_id' => $locked->id,
                'provider' => $method,
                'method' => $method,
                'status' => 'pending',
                'amount' => Money::normalize((string) $locked->grand_total),
                'currency' => $locked->currency,
                'idempotency_key' => ($idempotencyKey !== null && $idempotencyKey !== '')
                    ? $idempotencyKey : null,
            ]);

            $locked->update([
                'payment_method' => $method,
                'payment_status' => 'pending',
            ]);

            PaymentStatusHistory::record($payment, null, 'pending', $actor?->id,
                $actor !== null && $actor->isAdmin() ? 'admin' : 'customer');
            AuditLogger::log($actor?->id, 'payment.intent_created', $payment, null, [
                'order_id' => $locked->id,
                'method' => $method,
                'amount' => (string) $payment->amount,
                'currency' => $payment->currency,
            ]);

            return $payment;
        });
    }

    /**
     * Admin-only status transition (mark COD collected, manual transfer
     * verified, refund recorded, ...). Refunds here record the fact; no
     * money moves through code for placeholder drivers.
     */
    public function transition(Payment $payment, string $to, User $actor, ?string $note = null): Payment
    {
        if (! $actor->isAdmin()) {
            throw new SaveraApiException(
                'FORBIDDEN',
                'تغيير حالة الدفع متاح للإدارة بس.',
                403
            );
        }

        return DB::transaction(function () use ($payment, $to, $actor, $note) {
            $lockedPayment = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $order = Order::query()->whereKey($lockedPayment->order_id)->lockForUpdate()->firstOrFail();

            return $this->applyTransition($lockedPayment, $order, $to, $actor->id, 'admin', $note);
        });
    }

    private function applyTransition(
        Payment $payment,
        Order $order,
        string $to,
        ?int $actorId,
        string $source,
        ?string $note,
    ): Payment {
        $from = $payment->status;
        $allowed = self::TRANSITIONS[$from] ?? [];
        if (! in_array($to, $allowed, true)) {
            throw new SaveraApiException(
                'INVALID_PAYMENT_TRANSITION',
                'الانتقال ده لحالة الدفع مش مسموح.',
                422,
                ['from' => $from, 'to' => $to, 'allowed' => $allowed]
            );
        }

        if ($to === 'paid') {
            if ($order->grand_total === null
                || Money::compare((string) $payment->amount, (string) $order->grand_total) !== 0
                || strtoupper((string) $payment->currency) !== strtoupper((string) $order->currency)) {
                throw new SaveraApiException(
                    'PAYMENT_AMOUNT_MISMATCH',
                    'مبلغ الدفع مش مطابق لإجمالي الطلب الحالي، فمش هيتسجل مدفوع.',
                    409,
                    ['payment_amount' => (string) $payment->amount,
                     'order_total' => $order->grand_total !== null ? (string) $order->grand_total : null]
                );
            }
        }

        $updated = Payment::query()
            ->whereKey($payment->id)
            ->where('status', $from)
            ->update([
                'status' => $to,
                'paid_at' => $to === 'paid' ? now() : $payment->paid_at,
                'failed_at' => $to === 'failed' ? now() : $payment->failed_at,
                'updated_at' => now(),
            ]);
        if ($updated !== 1) {
            throw new SaveraApiException(
                'INVALID_PAYMENT_TRANSITION',
                'حالة الدفع اتغيّرت في نفس اللحظة. حدّث الصفحة وحاول تاني.',
                409,
                ['from' => $from, 'to' => $to]
            );
        }

        $this->syncOrderPaymentStatus($order, $to, $payment->id);

        PaymentStatusHistory::record($payment, $from, $to, $actorId, $source, $note);
        AuditLogger::log($actorId, 'payment.status_changed', $payment,
            ['status' => $from], ['status' => $to, 'order_id' => $order->id]);

        return $payment->fresh();
    }

    private function syncOrderPaymentStatus(Order $order, string $paymentTo, int $paymentId): void
    {
        $next = match ($paymentTo) {
            'paid' => 'paid',
            'refunded' => 'refunded',
            'failed' => $this->hasPaidPayment($order, $paymentId) ? 'paid' : 'failed',
            // Cancelling the pending attempt returns the order to unpaid
            // (unless another payment already paid it, or another method
            // still has a pending attempt).
            'cancelled' => $this->hasPaidPayment($order, $paymentId)
                ? 'paid'
                : (Payment::query()->where('order_id', $order->id)
                    ->where('status', 'pending')->whereKeyNot($paymentId)->exists()
                    ? 'pending' : 'unpaid'),
            default => $order->payment_status,
        };

        if ($next !== $order->payment_status) {
            $order->update(['payment_status' => $next]);
        }
    }

    private function hasPaidPayment(Order $order, int $exceptPaymentId): bool
    {
        return Payment::query()
            ->where('order_id', $order->id)
            ->where('status', 'paid')
            ->whereKeyNot($exceptPaymentId)
            ->exists();
    }

    private function findByProviderIdempotencyKey(string $provider, string $key): ?Payment
    {
        return Payment::query()
            ->where('provider', $provider)
            ->where('idempotency_key', $key)
            ->first();
    }

    /**
     * Same provider + same key: only the identical payload (same order,
     * same method) may return the original payment. Anything else is a
     * key-reuse conflict, never a silent second payment and never
     * another order's payment disclosed as this one's.
     */
    private function assertSameIntentPayload(Payment $existing, Order $order, string $method): Payment
    {
        if ($existing->order_id !== $order->id || $existing->method !== $method) {
            throw new SaveraApiException(
                'IDEMPOTENCY_KEY_REUSED',
                'مفتاح إعادة المحاولة ده اتستخدم قبل كده لطلب أو طريقة دفع مختلفة.',
                409
            );
        }

        return $existing;
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        return in_array((string) $e->getCode(), ['23000', '23505'], true)
            || str_contains(strtolower($e->getMessage()), 'unique');
    }
}
