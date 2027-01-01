<?php

namespace App\Services;

use App\Exceptions\SaveraApiException;
use App\Models\Order;
use App\Models\PaymentEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Payment-event intake structure (Phase 01, spec §1.1/§4.11). No real
 * gateway is wired and no "paid" screen exists. A callback must carry a
 * valid HMAC-SHA256 signature over the raw body with the server-side
 * secret; forged callbacks change nothing (AC-PAY-02) and replays are
 * idempotent via the (provider, provider_event_id) unique key (AC-PAY-03).
 * Wiring a real provider is Phase 02, after the client chooses payment.
 *
 * Panel5 hardening:
 *  - Event-ID poisoning: a forged callback recorded under a provider
 *    event id must not corrupt the legitimate callback that later arrives
 *    with the same id. The verified callback rewrites the audit row
 *    (signature_valid, payload hash, result, order) instead of inheriting
 *    the forged row's 'invalid_signature' verdict via firstOrCreate.
 *  - Amount verification: payment_succeeded must carry amount + currency
 *    matching the order's grand_total. Missing, mismatched, or
 *    unverifiable (shipping still unknown, so no final total exists)
 *    amounts never mark an order paid.
 */
class PaymentCallbackService
{
    /**
     * @param  array{provider_event_id:string,event_type:string,order_public_id:?string,amount:?string,currency:?string}  $payload
     * @return array{result:string,order:?Order}
     */
    public function handle(string $provider, string $rawBody, ?string $signature, array $payload): array
    {
        $secret = (string) config('savera.payment_callback_secret', '');
        $payloadHash = hash('sha256', $rawBody);

        // Provider allowlist (commerce slice): enforced only once
        // operations configure it, so the legacy signed-callback intake
        // keeps working until a gateway is chosen. Unknown providers are
        // refused before any signature/state handling; the attempt is
        // still audit-recorded like other unverified callbacks.
        $allowedProviders = config('savera.payment_callback_providers');
        if (is_array($allowedProviders) && ! in_array($provider, $allowedProviders, true)) {
            $this->record($provider, $payload, false, $payloadHash, 'provider_not_allowed');
            throw new SaveraApiException('PROVIDER_NOT_ALLOWED', 'مزود الدفع ده مش معروف.', 404);
        }

        if ($secret === '') {
            // No gateway configured: nothing can be verified, nothing changes.
            $this->record($provider, $payload, false, $payloadHash, 'gateway_not_configured');
            throw new SaveraApiException('PAYMENT_NOT_CONFIGURED', 'الدفع الإلكتروني لسه ما اتفعّلش.', 503);
        }

        $expected = hash_hmac('sha256', $rawBody, $secret);
        $signatureValid = $signature !== null && hash_equals($expected, $signature);

        if (! $signatureValid) {
            $this->record($provider, $payload, false, $payloadHash, 'invalid_signature');
            Log::warning('savera.payment_callback.invalid_signature', [
                'provider' => $provider,
                'provider_event_id' => $payload['provider_event_id'] ?? null,
                // Redacted: no body, no secret, no signature value.
            ]);
            throw new SaveraApiException('INVALID_SIGNATURE', 'توقيع إشعار الدفع غير صالح.', 401);
        }

        return DB::transaction(function () use ($provider, $payload, $payloadHash) {
            $existing = PaymentEvent::query()
                ->where('provider', $provider)
                ->where('provider_event_id', $payload['provider_event_id'])
                ->lockForUpdate()
                ->first();
            if ($existing !== null && $existing->processed_at !== null && $existing->signature_valid) {
                return ['result' => 'already_processed', 'order' => $existing->order];
            }

            $order = isset($payload['order_public_id'])
                ? Order::query()->where('public_id', $payload['order_public_id'])->lockForUpdate()->first()
                : null;

            $result = 'ignored';
            if ($order !== null) {
                $result = match ($payload['event_type']) {
                    'payment_succeeded' => $this->markPaid($order, $payload),
                    'payment_failed' => $this->markFailed($order),
                    default => 'ignored',
                };
            }

            // Rewrite (not firstOrCreate): if a forged/unconfigured attempt
            // pre-created this event id, the verified verdict replaces it.
            $event = PaymentEvent::query()->updateOrCreate(
                ['provider' => $provider, 'provider_event_id' => $payload['provider_event_id']],
                [
                    'order_id' => $order?->id,
                    'event_type' => $payload['event_type'],
                    'signature_valid' => true,
                    'payload_hash' => $payloadHash,
                    'result' => $result,
                    'processed_at' => now(),
                    'created_at' => $existing?->created_at ?? now(),
                ]
            );

            return ['result' => $result, 'order' => $order];
        });
    }

    private function markPaid(Order $order, array $payload): string
    {
        if ($order->payment_status === 'paid') {
            return 'paid';
        }

        $amount = $payload['amount'] ?? null;
        $currency = $payload['currency'] ?? null;
        if ($amount === null || $amount === '' || $currency === null || $currency === '') {
            Log::warning('savera.payment_callback.amount_missing', [
                'order_public_id' => $order->public_id,
            ]);

            return 'amount_missing'; // not paid: nothing verified the sum
        }
        if ($order->grand_total === null) {
            // Shipping unknown => no final total exists to verify against.
            // A gateway must not collect against a non-final total.
            return 'amount_unverifiable';
        }
        if (strtoupper((string) $currency) !== strtoupper((string) $order->currency)
            || Money::compare((string) $amount, (string) $order->grand_total) !== 0) {
            Log::warning('savera.payment_callback.amount_mismatch', [
                'order_public_id' => $order->public_id,
                // Amounts are order facts, not secrets; body/signature stay out.
                'expected' => (string) $order->grand_total,
                'received' => (string) $amount,
            ]);

            return 'amount_mismatch'; // not paid
        }

        $order->update(['payment_status' => 'paid']);
        AuditLogger::log(null, 'order.payment_paid', $order, null, ['payment_status' => 'paid']);

        return 'paid';
    }

    private function markFailed(Order $order): string
    {
        if ($order->payment_status !== 'paid') {
            $order->update(['payment_status' => 'failed']);
        }

        return 'failed';
    }

    private function record(
        string $provider,
        array $payload,
        bool $signatureValid,
        string $payloadHash,
        string $result,
        ?Order $order = null,
    ): PaymentEvent {
        // Unverified attempts are audit rows only: they never set
        // processed_at, so they cannot block or impersonate the verified
        // callback for the same event id.
        return PaymentEvent::query()->firstOrCreate(
            ['provider' => $provider, 'provider_event_id' => $payload['provider_event_id'] ?? 'unknown'],
            [
                'order_id' => $order?->id,
                'event_type' => $payload['event_type'] ?? 'unknown',
                'signature_valid' => $signatureValid,
                'payload_hash' => $payloadHash,
                'result' => $result,
                'created_at' => now(),
            ]
        );
    }
}
