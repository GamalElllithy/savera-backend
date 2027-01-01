<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\SaveraApiException;
use App\Http\Controllers\Api\V1\Concerns\RejectsClientMoney;
use App\Http\Controllers\Controller;
use App\Services\CartService;
use App\Services\CouponService;
use App\Services\QuoteService;
use App\Services\StockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CartController extends Controller
{
    use RejectsClientMoney;

    public function __construct(
        private CartService $carts,
        private CouponService $coupons,
        private QuoteService $quotes,
        private StockService $stock,
    ) {}

    public function store(Request $request): JsonResponse
    {
        if ($request->user() !== null) {
            $cart = $this->carts->cartForUser($request->user());

            return response()->json(['data' => $this->carts->present($cart)]);
        }

        ['cart' => $cart, 'guest_token' => $token] = $this->carts->createGuestCart();

        return response()->json([
            'data' => $this->carts->present($cart),
            'guest_token' => $token, // shown once; only its hash is stored
        ], 201);
    }

    public function show(Request $request, string $publicId): JsonResponse
    {
        ['cart' => $cart, 'notices' => $notices, 'guest_token' => $token] = $this->resolve($request, $publicId);

        $payload = ['data' => $this->carts->present($cart, $notices)];
        if ($token !== null) {
            $payload['guest_token'] = $token;
        }

        return response()->json($payload);
    }

    public function upsertItem(Request $request, string $publicId): JsonResponse
    {
        $this->rejectClientMoneyFields($request);
        $validated = $request->validate([
            'variant_id' => ['required', 'integer'],
            'quantity' => ['required', 'integer', 'min:1'],
        ]);
        ['cart' => $cart, 'notices' => $notices] = $this->resolve($request, $publicId);
        $this->carts->upsertItem($cart, (int) $validated['variant_id'], (int) $validated['quantity']);

        return response()->json(['data' => $this->carts->present($cart->fresh(), $notices)]);
    }

    public function removeItem(Request $request, string $publicId, int $variantId): JsonResponse
    {
        ['cart' => $cart, 'notices' => $notices] = $this->resolve($request, $publicId);
        $this->carts->removeItem($cart, $variantId);

        // present() re-evaluates the coupon and drops it with a notice if
        // its condition fell (AC-COUP-03).
        return response()->json(['data' => $this->carts->present($cart->fresh(), $notices)]);
    }

    public function applyCoupon(Request $request, string $publicId): JsonResponse
    {
        $this->rejectClientMoneyFields($request);
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:64'],
            // A second code in one request hits the stacking rule (AC-COUP-04).
            'codes' => ['sometimes', 'array'],
            'codes.*' => ['string', 'max:64'],
        ]);
        ['cart' => $cart, 'notices' => $notices] = $this->resolve($request, $publicId);

        if (! empty($validated['codes']) && count($validated['codes']) > 1) {
            ['lines' => $lines] = $this->carts->validatedLines($cart);
            $quote = $this->quotes->quote($lines, null, null, $notices);
            $coupons = array_map(fn ($code) => $this->coupons->findByCode($code), $validated['codes']);
            $this->coupons->evaluateStack($coupons, $quote['subtotal'], $quote['net_after_discounts']);
            // Stacking allowed: only the first code is stored on the cart in
            // Phase 01; multi-coupon orders need a schema decision first.
            throw new SaveraApiException(
                'COUPON_STACKING_NOT_ALLOWED',
                'مش ممكن استخدام أكتر من كوبون في نفس الطلب.',
                422
            );
        }

        // Validate against the current cart before storing the code.
        ['lines' => $lines] = $this->carts->validatedLines($cart);
        if ($lines === []) {
            throw new SaveraApiException('EMPTY_CART', 'السلة فاضية.', 422);
        }
        $this->quotes->quote($lines, $validated['code'], null, $notices);
        $cart->update(['coupon_code' => strtoupper(trim($validated['code']))]);

        return response()->json(['data' => $this->carts->present($cart->fresh(), $notices)]);
    }

    public function removeCoupon(Request $request, string $publicId): JsonResponse
    {
        ['cart' => $cart, 'notices' => $notices] = $this->resolve($request, $publicId);
        $cart->update(['coupon_code' => null]);

        return response()->json(['data' => $this->carts->present($cart->fresh(), $notices)]);
    }

    public function quote(Request $request, string $publicId): JsonResponse
    {
        $this->rejectClientMoneyFields($request);
        $validated = $request->validate([
            'governorate' => ['sometimes', 'nullable', 'string', 'max:120'],
            // Fulfilment selection for the quote (checkout-wiring
            // slice): omitted = legacy delivery-computed quote;
            // 'pickup' quotes the recorded pickup amount (or honest
            // null) and is refused while pickup is unavailable, so the
            // fingerprint confirm later verifies covers the amount the
            // customer actually saw for the method they picked.
            'delivery_method' => ['sometimes', 'nullable', Rule::in(['delivery', 'pickup'])],
        ]);
        ['cart' => $cart, 'notices' => $notices] = $this->resolve($request, $publicId);
        ['lines' => $lines, 'notices' => $lineNotices] = $this->carts->validatedLines($cart);

        if ($lines === []) {
            throw new SaveraApiException('EMPTY_CART', 'السلة فاضية.', 422);
        }

        // Hold stock for the checkout window when a TTL is configured.
        $this->stock->reserveForCart($cart->id, $lines);

        $quote = $this->quotes->quote(
            $lines,
            $cart->coupon_code,
            $validated['governorate'] ?? null,
            array_merge($notices, $lineNotices),
            $validated['delivery_method'] ?? null
        );

        return response()->json(['data' => QuoteService::publicQuote($quote)]);
    }

    private function resolve(Request $request, string $publicId): array
    {
        return $this->carts->resolve(
            $publicId,
            $request->header('X-Cart-Token'),
            $request->user()
        );
    }
}
