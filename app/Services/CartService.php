<?php

namespace App\Services;

use App\Exceptions\SaveraApiException;
use App\Models\Cart;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Server-side cart (spec §1.1, §4.6). Every read that matters revalidates
 * price, stock and product existence and reports changes as notices —
 * never silently (AC-CART-02/05, AC-COUP-03).
 */
class CartService
{
    public function __construct(
        private QuoteService $quotes,
        private SettingsRepository $settings,
    ) {}

    /** @return array{cart:Cart,guest_token:string} token shown once, stored hashed */
    public function createGuestCart(): array
    {
        $ttlDays = $this->settings->get('guest_cart_ttl_days');
        if ($ttlDays === null || $ttlDays === '') {
            // Production TTL is a missing operations decision (spec §10.8);
            // refuse rather than invent a lifetime.
            throw new SaveraApiException(
                'CONFIG_MISSING',
                'إعداد مدة سلة الزائر لسه ما اتحددش من الإدارة.',
                503,
                ['setting' => 'guest_cart_ttl_days']
            );
        }

        $token = Str::random(64);
        $cart = Cart::query()->create([
            'public_id' => (string) Str::uuid(),
            'guest_token_hash' => hash('sha256', $token),
            'status' => 'active',
            'expires_at' => now()->addDays((int) $ttlDays),
        ]);

        return ['cart' => $cart, 'guest_token' => $token];
    }

    public function cartForUser(User $user): Cart
    {
        return DB::transaction(function () use ($user) {
            $cart = Cart::query()
                ->where('user_id', $user->id)->where('status', 'active')
                ->lockForUpdate()->first();
            if ($cart === null) {
                $cart = Cart::query()->create([
                    'public_id' => (string) Str::uuid(),
                    'user_id' => $user->id,
                    'status' => 'active',
                ]);
            }

            return $cart;
        });
    }

    /**
     * Resolve a cart by public id for its owner only. A guest cart needs its
     * token; someone else's cart is a plain 404 (no existence leak).
     * An expired guest cart is replaced with a fresh one plus a notice.
     *
     * @return array{cart:Cart,notices:array,guest_token:?string}
     */
    public function resolve(string $publicId, ?string $guestToken, ?User $user, bool $allowConverted = false): array
    {
        $cart = Cart::query()->where('public_id', $publicId)->first();
        if ($cart === null || ! $this->owns($cart, $guestToken, $user)) {
            throw new SaveraApiException('NOT_FOUND', 'السلة دي مش موجودة.', 404);
        }

        // A converted/merged/abandoned cart is closed. Only checkout may
        // resolve it (allowConverted), and only so an idempotent retry with
        // the original key can return the original order; CheckoutService
        // rejects any other confirm against a non-active cart. Every other
        // cart endpoint refuses here, so a converted cart can never be
        // refilled or re-quoted into a duplicate order.
        if ($cart->status !== 'active' && ! ($allowConverted && $cart->status === 'converted')) {
            throw new SaveraApiException(
                'CART_NOT_ACTIVE',
                'السلة دي اتقفلت خلاص. ابدأ سلة جديدة.',
                409,
                ['status' => $cart->status]
            );
        }

        if ($cart->isExpiredGuestCart()) {
            $cart->update(['status' => 'abandoned']);
            $fresh = $this->createGuestCart();

            return [
                'cart' => $fresh['cart'],
                'guest_token' => $fresh['guest_token'],
                'notices' => [[
                    'code' => 'CART_EXPIRED_REPLACED',
                    'message_ar' => 'السلة القديمة انتهت صلاحيتها وبدأنا سلة جديدة.',
                ]],
            ];
        }

        return ['cart' => $cart, 'notices' => [], 'guest_token' => null];
    }

    private function owns(Cart $cart, ?string $guestToken, ?User $user): bool
    {
        if ($cart->user_id !== null) {
            return $user !== null && $user->id === $cart->user_id;
        }

        return $guestToken !== null && $cart->guest_token_hash !== null
            && hash_equals($cart->guest_token_hash, hash('sha256', $guestToken));
    }

    /**
     * Revalidate items against the live catalogue.
     *
     * @return array{lines:array,notices:array} lines for QuoteService
     */
    public function validatedLines(Cart $cart): array
    {
        $notices = [];
        $lines = [];

        foreach ($cart->items()->with('variant.product')->get() as $item) {
            $variant = $item->variant;
            if ($variant === null || $variant->trashed() || ! $variant->isSellable()) {
                $item->delete();
                $notices[] = [
                    'code' => 'PRODUCT_REMOVED_FROM_CART',
                    'message_ar' => 'منتج كان في سلتك ما بقاش متاح واتشال منها.',
                    'variant_id' => $item->variant_id,
                ];
                continue;
            }
            if (Money::compare((string) $item->price_at_add, (string) $variant->price) !== 0) {
                $notices[] = [
                    'code' => 'PRICE_UPDATED',
                    'message_ar' => 'السعر اتحدّث.',
                    'variant_id' => $variant->id,
                    'old_price' => Money::normalize((string) $item->price_at_add),
                    'new_price' => Money::normalize((string) $variant->price),
                ];
                $item->update(['price_at_add' => $variant->price]);
            }
            if ($item->quantity > $variant->availableQuantity(excludeCartId: $cart->id)) {
                $notices[] = [
                    'code' => 'QUANTITY_EXCEEDS_AVAILABLE',
                    'message_ar' => 'الكمية المطلوبة أكبر من المتاح حاليًا.',
                    'variant_id' => $variant->id,
                    'available_quantity' => $variant->availableQuantity(excludeCartId: $cart->id),
                ];
            }
            $lines[] = ['variant' => $variant, 'quantity' => $item->quantity];
        }

        return ['lines' => $lines, 'notices' => $notices];
    }

    /** Full cart payload: revalidated lines + quote + notices. */
    public function present(Cart $cart, array $extraNotices = []): array
    {
        ['lines' => $lines, 'notices' => $notices] = $this->validatedLines($cart);
        $notices = array_merge($extraNotices, $notices);

        // Re-evaluate the applied coupon; drop it with a notice if its
        // condition fell after a cart change (AC-COUP-03).
        $couponCode = $cart->coupon_code;
        if ($couponCode !== null && $lines !== []) {
            try {
                $quote = $this->quotes->quote($lines, $couponCode, null, $notices);
            } catch (SaveraApiException $e) {
                $cart->update(['coupon_code' => null]);
                $notices[] = [
                    'code' => 'COUPON_REMOVED',
                    'message_ar' => 'الكوبون اتشال لأن شرطه ما بقاش متحقق: '.$e->messageAr,
                    'reason_code' => $e->errorCode,
                    'details' => $e->details,
                ];
                $quote = $this->quotes->quote($lines, null, null, $notices);
            }
        } else {
            if ($couponCode !== null && $lines === []) {
                $cart->update(['coupon_code' => null]);
            }
            $quote = $this->quotes->quote($lines, null, null, $notices);
        }

        return array_merge(
            ['cart_id' => $cart->public_id, 'status' => $cart->status],
            QuoteService::publicQuote($quote)
        );
    }

    public function upsertItem(Cart $cart, int $variantId, int $quantity): void
    {
        $this->assertActive($cart);
        if ($quantity < 1) {
            throw new SaveraApiException('INVALID_QUANTITY', 'الكمية لازم تكون 1 على الأقل.', 422);
        }
        $variant = ProductVariant::query()->with('product')->find($variantId);
        if ($variant === null || ! $variant->isSellable()) {
            throw new SaveraApiException('NOT_FOUND', 'المنتج ده مش متاح.', 404, ['variant_id' => $variantId]);
        }
        $available = $variant->availableQuantity();
        if ($quantity > $available) {
            throw new SaveraApiException(
                'OUT_OF_STOCK',
                "المتاح حاليًا {$available} بس.",
                422,
                ['variant_id' => $variantId, 'available_quantity' => $available]
            );
        }

        $cart->items()->updateOrCreate(
            ['variant_id' => $variantId],
            ['quantity' => $quantity, 'price_at_add' => $variant->price]
        );
    }

    public function removeItem(Cart $cart, int $variantId): void
    {
        $this->assertActive($cart);
        $cart->items()->where('variant_id', $variantId)->delete();
    }

    /** Merge a guest cart into the user's cart on login (AC-CART-03). */
    public function mergeGuestIntoUser(Cart $guestCart, User $user): Cart
    {
        $this->assertActive($guestCart);

        return DB::transaction(function () use ($guestCart, $user) {
            $userCart = $this->cartForUser($user);

            foreach ($guestCart->items()->with('variant')->get() as $item) {
                $variant = $item->variant;
                if ($variant === null || ! $variant->isSellable()) {
                    continue;
                }
                $existing = $userCart->items()->where('variant_id', $variant->id)->first();
                $mergedQty = ($existing?->quantity ?? 0) + $item->quantity;
                $capped = min($mergedQty, max(0, $variant->availableQuantity()));
                if ($capped < 1) {
                    $existing?->delete();
                    continue;
                }
                $userCart->items()->updateOrCreate(
                    ['variant_id' => $variant->id],
                    ['quantity' => $capped, 'price_at_add' => $variant->price]
                );
            }

            if ($userCart->coupon_code === null && $guestCart->coupon_code !== null) {
                $userCart->update(['coupon_code' => $guestCart->coupon_code]);
            }
            $guestCart->update(['status' => 'merged', 'merged_into_cart_id' => $userCart->id]);

            return $userCart->fresh();
        });
    }

    private function assertActive(Cart $cart): void
    {
        if ($cart->status !== 'active') {
            throw new SaveraApiException(
                'CART_NOT_ACTIVE',
                'السلة دي اتقفلت خلاص. ابدأ سلة جديدة.',
                409,
                ['status' => $cart->status]
            );
        }
    }

    /** Scheduled cleanup of expired guest carts (spec §4.6). */
    public function cleanupExpiredGuestCarts(): int
    {
        $expired = Cart::query()
            ->whereNull('user_id')
            ->whereIn('status', ['active', 'abandoned'])
            ->where('expires_at', '<', now())
            ->get();

        foreach ($expired as $cart) {
            $cart->items()->delete();
            $cart->delete();
        }

        return $expired->count();
    }
}
