<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\RejectsClientMoney;
use App\Http\Controllers\Controller;
use App\Services\CartService;
use App\Services\CheckoutService;
use App\Services\ShippingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CheckoutController extends Controller
{
    use RejectsClientMoney;

    public function __construct(
        private CartService $carts,
        private CheckoutService $checkout,
    ) {}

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
        ]);

        ['cart' => $cart] = $this->carts->resolve(
            $validated['cart_id'],
            $request->header('X-Cart-Token'),
            $request->user()
        );

        $order = $this->checkout->confirm(
            $cart,
            $validated['quote_fingerprint'],
            $validated['customer'],
            $validated['consent'],
            $validated['idempotency_key'],
            $request->user()
        );

        return response()->json(['data' => OrderPresenter::present($order)], 201);
    }
}
