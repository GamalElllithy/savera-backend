<?php

namespace App\Services;

use App\Exceptions\SaveraApiException;
use App\Models\Order;
use App\Models\PaymentEvent;
use Illuminate\Support\Facades\Log;

/**
 * Payment-event intake structure (Phase 01, spec §1.1/§4.11). No real
 * gateway is wired and no "paid" screen exists. A callback must carry a
 * valid HMAC-SHA256 signature over the raw body with the server-side
 * secret; forged callbacks change nothing (AC-PAY-02) and replays are
 * idempotent via the (provider, provider_event_id) unique key (AC-PAY-03).
 * Wiring a real provider is Phase 02, after the client chooses payment.
 */
class PaymentCallbackService
{
    /**
     * @param  array{provider_event_id:string,event_type:string,order_public_id:?string}  $payload
     * @return array{result:string,order:?Order}
     */
    public function handle(string $provider, string $rawBody, ?string $signature, array $payload): array
    {
        $secret = (string) config('savera.payment_callback_secret', '');
        $payloadHash = hash('sha256', $rawBody);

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

        $existing = PaymentEvent::query()
            ->where('provider', $provider)
            ->where('provider_event_id', $payload['provider_event_id'])
            ->first();
        if ($existing !== null && $existing->processed_at !== null) {
            return ['result' => 'already_processed', 'order' => $existing->order];
        }

        $order = isset($payload['order_public_id'])
            ? Order::query()->where('public_id', $payload['order_public_id'])->first()
            : null;

        $result = 'ignored';
        if ($order !== null) {
            $result = match ($payload['event_type']) {
                'payment_succeeded' => $this->markPaid($order),
                'payment_failed' => $this->markFailed($order),
                default => 'ignored',
            };
        }

        $event = $this->record($provider, $payload, true, $payloadHash, $result, $order);
        $event->update(['processed_at' => now()]);

        return ['result' => $result, 'order' => $order];
    }

    private function markPaid(Order $order): string
    {
        if ($order->payment_status !== 'paid') {
            $order->update(['payment_status' => 'paid']);
            AuditLogger::log(null, 'order.payment_paid', $order, null, ['payment_status' => 'paid']);
        }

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
