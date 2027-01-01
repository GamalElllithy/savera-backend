<?php

namespace Tests\Support;

use App\Models\Coupon;
use App\Models\Offer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\SettingsRepository;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Shared fixtures. Every price/rate here is a TEST FIXTURE injected through
 * the database/settings — never a client value and never the unconfirmed
 * displayed estimate. P = fixture unit price, B = fixture bundle price.
 */
trait SaveraFixtures
{
    /** Fixture unit price P for the 50ML variant. */
    protected string $P = '200.00';

    /**
     * Fixture bundle price B for 4x50ML. Must satisfy B < 3P (spec §5.1
     * clarification 2026-12-31): second-half-price twice on 4 units = 3P,
     * so the §5.1 examples only hold when the bundle is cheapest, B < 3P.
     * P=200, B=500 => saving 4P-B = 300.
     */
    protected string $B = '500.00';

    protected function setUpSavera(): void
    {
        $settings = app(SettingsRepository::class);
        // Fixture-only operational values so flows can run in tests.
        $settings->set('guest_cart_ttl_days', 30);
        $settings->set('stock_reservation_ttl_minutes', 15);
        // Fixture-only tax config; production stays unrecorded until the
        // client confirms (checkout must refuse while unrecorded).
        $settings->set('prices_include_tax', false);
        $settings->set('tax_rate', '0.10');
        $settings->set('privacy_consent_text_version', 'fixture-consent-v1');
    }

    protected function makeProduct(array $overrides = []): Product
    {
        return Product::query()->create(array_merge([
            'slug' => 'savera-fixture-'.Str::random(6),
            'name_ar' => 'عطر تجريبي',
            'name_en' => 'Fixture Perfume',
            'description_ar' => 'وصف تجريبي',
            'status' => 'active',
            'seo_title' => 'عطر تجريبي | SAVERA',
            'seo_description' => 'وصف SEO تجريبي',
        ], $overrides));
    }

    protected function makeVariant(Product $product, array $overrides = []): ProductVariant
    {
        return ProductVariant::query()->create(array_merge([
            'product_id' => $product->id,
            'sku' => 'SKU-'.strtoupper(Str::random(8)),
            'label_ar' => '50 مل',
            'label_en' => '50ML',
            'size_ml' => 50,
            'price' => $this->P,
            'currency' => 'EGP',
            'stock_quantity' => 100, // AC-OFFER-01 cases reserve 2+3+4+6 before qty 8; stock must exceed 23 total
            'status' => 'active',
        ], $overrides));
    }

    protected function makeOffer(array $overrides = []): Offer
    {
        return Offer::query()->create(array_merge([
            'code' => 'offer_'.Str::random(6),
            'name_ar' => 'عرض تجريبي',
            'type' => 'second_half_price',
            'config' => [],
            'priority' => 10,
            'stackable' => false,
            'status' => 'active',
        ], $overrides));
    }

    protected function bundleOffer(ProductVariant $variant, int $priority = 10, ?string $bundlePrice = null): Offer
    {
        return $this->makeOffer([
            'code' => 'bundle_4x50',
            'name_ar' => 'باندل 4 × 50 مل',
            'type' => 'bundle_fixed_price',
            'config' => ['variant_id' => $variant->id, 'quantity' => 4, 'bundle_price' => $bundlePrice ?? $this->B],
            'priority' => $priority,
        ]);
    }

    protected function halfPriceOffer(ProductVariant $variant, int $priority = 20): Offer
    {
        return $this->makeOffer([
            'code' => 'second_half',
            'name_ar' => 'الثاني بنصف السعر',
            'type' => 'second_half_price',
            'config' => ['eligible_variant_ids' => [$variant->id]],
            'priority' => $priority,
        ]);
    }

    protected function makeCoupon(array $overrides = []): Coupon
    {
        return Coupon::query()->create(array_merge([
            'code' => 'FIXTURE10',
            'type' => 'percentage',
            'value' => '10.00',
            'status' => 'active',
        ], $overrides));
    }

    protected function makeUser(string $role = 'customer'): User
    {
        $user = User::query()->create([
            'name' => 'Fixture '.$role,
            'email' => $role.'-'.Str::random(6).'@example.test',
            'password' => Hash::make('fixture-password'),
        ]);
        // role may not be in the host User model's $fillable (README step 2);
        // mass assignment would silently drop it and the DB default
        // ('customer') would win, so set it explicitly.
        $user->forceFill(['role' => $role])->save();

        return $user;
    }

    /**
     * Direct fixture order (commerce slice tests). All amounts are TEST
     * FIXTURES. Defaults: confirmed, unpaid, final total recorded.
     * Pass grand_total/shipping_amount null for the unknown-shipping case.
     */
    protected function makeOrder(array $overrides = [], ?ProductVariant $variant = null): \App\Models\Order
    {
        $order = \App\Models\Order::query()->create(array_merge([
            'public_id' => (string) Str::uuid(),
            'order_number' => 'FIX-'.strtoupper(Str::random(8)),
            'customer_name' => 'عميل تجريبي',
            'customer_phone' => '01550000000',
            'governorate' => 'القاهرة',
            'status' => 'confirmed',
            'payment_status' => 'unpaid',
            'subtotal' => $this->P,
            'discount_total' => '0.00',
            'tax_amount' => '20.00',
            'tax_mode' => 'exclusive',
            'tax_rate_snapshot' => '0.1000',
            'shipping_amount' => '50.00',
            'shipping_status' => 'quoted',
            'grand_total' => '270.00',
            'currency' => 'EGP',
            'idempotency_key' => (string) Str::uuid(),
            'consent_text_version' => 'fixture-consent-v1',
            'consented_at' => now(),
            'placed_at' => now(),
        ], $overrides));

        if ($variant !== null) {
            $order->items()->create([
                'variant_id' => $variant->id,
                'product_name_snapshot' => $variant->product->name_ar,
                'variant_label_snapshot' => $variant->label_ar,
                'sku_snapshot' => $variant->sku,
                'unit_price' => $variant->price,
                'quantity' => 1,
                'line_subtotal' => $variant->price,
                'line_discount' => '0.00',
                'tax_amount' => '20.00',
                'line_total' => $variant->price,
            ]);
        }

        return $order;
    }

    /** Create a guest cart through the API and add items. Returns [cartId, token]. */
    protected function guestCartWith(array $variantQuantities): array
    {
        $response = $this->postJson('/api/v1/carts')->assertCreated();
        $cartId = $response->json('data.cart_id');
        $token = $response->json('guest_token');

        foreach ($variantQuantities as $variantId => $quantity) {
            $this->withHeader('X-Cart-Token', $token)
                ->postJson("/api/v1/carts/{$cartId}/items", [
                    'variant_id' => $variantId,
                    'quantity' => $quantity,
                ])->assertOk();
        }

        return [$cartId, $token];
    }

    protected function quoteFingerprint(string $cartId, string $token): string
    {
        // Quote with the same governorate confirmPayload() confirms
        // with (README: "the frontend must quote with the same
        // governorate it confirms with"). Quoting governorate-less
        // prices shipping as unknown; once a recorded rate exists,
        // confirm recomputes with the rate and correctly refuses
        // 409 PRICE_CHANGED — that refusal is the security contract,
        // so the fixture, not the code, was wrong. With no recorded
        // rate shipping stays honestly unknown either way.
        return $this->withHeader('X-Cart-Token', $token)
            ->postJson("/api/v1/carts/{$cartId}/quote", ['governorate' => 'القاهرة'])
            ->assertOk()
            ->json('data.fingerprint');
    }

    protected function confirmPayload(string $cartId, string $fingerprint, array $overrides = []): array
    {
        return array_merge([
            'cart_id' => $cartId,
            'quote_fingerprint' => $fingerprint,
            'idempotency_key' => (string) Str::uuid(),
            'customer' => [
                'name' => 'عميل تجريبي',
                'phone' => '01550000000',
                'governorate' => 'القاهرة',
            ],
            'consent' => [
                'consented' => true,
                'consent_text_version' => 'fixture-consent-v1',
            ],
        ], $overrides);
    }
}
