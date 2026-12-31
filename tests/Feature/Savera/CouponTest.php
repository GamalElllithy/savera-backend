<?php

namespace Tests\Feature\Savera;

use App\Services\Money;
use App\Services\SettingsRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SaveraFixtures;
use Tests\TestCase;

/** AC-COUP-01..04. Fixture amounts only (600/500/400 pattern from the spec). */
class CouponTest extends TestCase
{
    use RefreshDatabase;
    use SaveraFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSavera();
    }

    public function test_AC_COUP_01_expired_coupon_rejected(): void
    {
        $variant = $this->makeVariant($this->makeProduct());
        $this->makeCoupon(['code' => 'OLD10', 'ends_at' => now()->subDay()]);
        [$cartId, $token] = $this->guestCartWith([$variant->id => 1]);

        $this->withHeader('X-Cart-Token', $token)
            ->postJson("/api/v1/carts/{$cartId}/coupon", ['code' => 'old10']) // case-insensitive
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'COUPON_EXPIRED');

        $cart = $this->withHeader('X-Cart-Token', $token)
            ->getJson("/api/v1/carts/{$cartId}")->assertOk()->json('data');
        $this->assertNull($cart['coupon']);
        $this->assertSame($this->P, $cart['net_after_discounts'], 'cart unchanged, no discount');
    }

    public function test_AC_COUP_02_distinct_coupon_rejection_reasons(): void
    {
        $variant = $this->makeVariant($this->makeProduct()); // P = 200 fixture
        $this->makeCoupon(['code' => 'SOON10', 'starts_at' => now()->addDay()]);
        $this->makeCoupon(['code' => 'GONE10', 'usage_limit' => 1, 'usage_count' => 1]);
        $this->makeCoupon(['code' => 'MIN500', 'min_subtotal' => '500.00']);
        [$cartId, $token] = $this->guestCartWith([$variant->id => 1]);

        $cases = [
            'SOON10' => 'COUPON_NOT_STARTED',
            'GONE10' => 'COUPON_EXHAUSTED',
            'MIN500' => 'COUPON_MIN_SUBTOTAL_NOT_MET',
            'NOPE' => 'COUPON_NOT_FOUND',
        ];
        foreach ($cases as $code => $expected) {
            $this->withHeader('X-Cart-Token', $token)
                ->postJson("/api/v1/carts/{$cartId}/coupon", ['code' => $code])
                ->assertStatus(422)
                ->assertJsonPath('error.code', $expected);
        }

        // Minimum rejection carries the exact missing amount (500 - 200 = 300).
        $this->withHeader('X-Cart-Token', $token)
            ->postJson("/api/v1/carts/{$cartId}/coupon", ['code' => 'MIN500'])
            ->assertJsonPath('error.details.missing_amount', '300.00');
    }

    public function test_AC_COUP_03_coupon_drops_when_cart_shrinks(): void
    {
        // Fixture pattern from the spec: cart 600, coupon min 500, shrink to 400.
        $variant = $this->makeVariant($this->makeProduct(), ['price' => '200.00', 'stock_quantity' => 10]);
        $this->makeCoupon(['code' => 'MIN500', 'min_subtotal' => '500.00']);
        [$cartId, $token] = $this->guestCartWith([$variant->id => 3]); // 600

        $this->withHeader('X-Cart-Token', $token)
            ->postJson("/api/v1/carts/{$cartId}/coupon", ['code' => 'MIN500'])
            ->assertOk()
            ->assertJsonPath('data.coupon.code', 'MIN500');

        $response = $this->withHeader('X-Cart-Token', $token)
            ->postJson("/api/v1/carts/{$cartId}/items", ['variant_id' => $variant->id, 'quantity' => 2])
            ->assertOk(); // now 400, below the minimum

        $this->assertNull($response->json('data.coupon'), 'coupon auto-dropped');
        $this->assertContains('COUPON_REMOVED', array_column($response->json('data.notices'), 'code'));
        $response->assertJsonPath('data.net_after_discounts', '400.00');
    }

    public function test_AC_COUP_04_two_coupons_stacking_rule(): void
    {
        $variant = $this->makeVariant($this->makeProduct());
        $this->makeCoupon(['code' => 'PCT10', 'type' => 'percentage', 'value' => '10.00']);
        $this->makeCoupon(['code' => 'FIX20', 'type' => 'fixed_amount', 'value' => '20.00']);
        [$cartId, $token] = $this->guestCartWith([$variant->id => 1]);

        // Default: stacking forbidden, explicit message.
        $this->withHeader('X-Cart-Token', $token)
            ->postJson("/api/v1/carts/{$cartId}/coupon", ['code' => 'PCT10', 'codes' => ['PCT10', 'FIX20']])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'COUPON_STACKING_NOT_ALLOWED');

        // When enabled by setting + both coupons: percentage first, then
        // fixed on the remainder. P=200: 10% => 180, then -20 => 160.
        app(SettingsRepository::class)->set('coupon_stacking_enabled', true);
        \App\Models\Coupon::query()->update(['stackable_with_coupons' => true]);

        $coupons = \App\Models\Coupon::query()->whereIn('code', ['FIX20', 'PCT10'])->get()->all();
        $result = app(\App\Services\CouponService::class)
            ->evaluateStack($coupons, $this->P, $this->P);
        $totalDiscount = Money::add($result[0]['discount'], $result[1]['discount']);
        $this->assertSame('PCT10', $result[0]['coupon']->code, 'percentage applies first');
        $this->assertSame(Money::sub($this->P, '160.00'), $totalDiscount);
    }

    public function test_coupon_min_basis_setting_changes_missing_amount(): void
    {
        // Extra coverage (spec §5.6): same cart, both bases.
        $variant = $this->makeVariant($this->makeProduct());
        $this->halfPriceOffer($variant);
        $this->makeCoupon(['code' => 'MIN340', 'min_subtotal' => '340.00']);
        [$cartId, $token] = $this->guestCartWith([$variant->id => 2]); // gross 400, net 300

        // net_after_offers (default): 300 < 340, missing 40.
        $this->withHeader('X-Cart-Token', $token)
            ->postJson("/api/v1/carts/{$cartId}/coupon", ['code' => 'MIN340'])
            ->assertStatus(422)
            ->assertJsonPath('error.details.missing_amount', '40.00');

        // gross_before_offers: 400 >= 340, coupon applies.
        app(SettingsRepository::class)->set('coupon_min_basis', 'gross_before_offers');
        $this->withHeader('X-Cart-Token', $token)
            ->postJson("/api/v1/carts/{$cartId}/coupon", ['code' => 'MIN340'])
            ->assertOk()
            ->assertJsonPath('data.coupon.code', 'MIN340');
    }
}
