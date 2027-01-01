<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\RejectsClientMoney;
use App\Http\Controllers\Controller;
use App\Services\CartService;
use App\Services\CheckoutService;
use App\Services\SettingsRepository;
use App\Services\ShippingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CheckoutController extends Controller
{
    use RejectsClientMoney;

    public function __construct(
        private CartService $carts,
        private CheckoutService $checkout,
    ) {}

    /**
     * Public checkout configuration for the storefront: only what the
     * customer must see/agree to. A null consent version means checkout
     * is not ready to open — the frontend must not invent a version, and
     * confirm refuses until operations record one.
     */
    public function config(
        SettingsRepository $settings,
        \App\Services\WhatsAppOrderService $whatsapp,
        ShippingService $shipping,
    ): JsonResponse {
        $version = $settings->get('privacy_consent_text_version');

        return response()->json(['data' => [
            'currency' => config('savera.currency', 'EGP'),
            'consent_text_version' => ($version === null || $version === '') ? null : (string) $version,
            'checkout_ready' => $version !== null && $version !== '' && $settings->taxConfig() !== null,
            'shipping_unknown_text' => ShippingService::UNKNOWN_TEXT,
            // Commerce slice, additive: honest availability flags only.
            // The WhatsApp number itself is never exposed here; the
            // per-order deep link comes from GET /orders/{id}/whatsapp.
            'whatsapp_available' => $whatsapp->isAvailable(),
            'pickup_available' => $shipping->pickupAvailable(),
        ]]);
    }

    public function confirm(Request $request): JsonResponse
    {
        $this->rejectClientMoneyFields($request);
        $validated = $request->validate([
            'cart_id' => ['required', 'string'],
            'quote_fingerprint' => ['required', 'string'],
            'idempotency_key' => ['required', 'string', 'max:128'],
            'customer.name' => ['required', 'string', 'max:190'],
            'customer.phone' => ['required', 'string', 'max:30'],
            'customer.email' => ['sometimes', 'nullable', 'email', 'max:190'],
            'customer.address_text' => ['sometimes', 'nullable', 'string'],
            'customer.governorate' => ['sometimes', 'nullable', 'string', 'max:120'],
            'consent.consented' => ['required', 'boolean'],
            'consent.consent_text_version' => ['required', 'string', 'max:64'],
            // Method selection (checkout-wiring slice), optional for
            // backward compatibility: omitted/null records no selection
            // (legacy flow). An explicit payment_method is validated
            // against the driver registry + recorded availability in
            // CheckoutService (unknown/unavailable = 422, same codes as
            // the payments endpoint); delivery_method is a closed
            // vocabulary here, with pickup availability enforced in the
            // service. Client money fields are rejected above as
            // always — amounts come from the server quote only.
            'payment_method' => ['sometimes', 'nullable', 'string', 'max:40'],
            'delivery_method' => ['sometimes', 'nullable', Rule::in(['delivery', 'pickup'])],
        ]);

        // allowConverted: an idempotent retry resolves its converted cart
        // so CheckoutService can return the original order; a new key on a
        // converted cart is rejected there with CART_NOT_ACTIVE.
        ['cart' => $cart] = $this->carts->resolve(
            $validated['cart_id'],
            $request->header('X-Cart-Token'),
            $request->user(),
            allowConverted: true
        );

        $order = $this->checkout->confirm(
            $cart,
            $validated['quote_fingerprint'],
            $validated['customer'],
            $validated['consent'],
            $validated['idempotency_key'],
            $request->user(),
            [
                'payment_method' => $validated['payment_method'] ?? null,
                'delivery_method' => $validated['delivery_method'] ?? null,
            ]
        );

        $response = response()->json(['data' => OrderPresenter::present($order)], 201);
        if (! $order->wasRecentlyCreated) {
            // Same scoped key + same payload: this is the original order,
            // not a new one. Frontend must not treat it as a second order.
            $response->headers->set('X-Idempotency-Replayed', 'true');
        }

        return $response;
    }
}
