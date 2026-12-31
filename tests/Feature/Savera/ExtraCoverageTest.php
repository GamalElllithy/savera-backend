<?php

namespace Tests\Feature\Savera;

use App\Models\CouponRedemption;
use App\Models\Order;
use App\Models\StockMovement;
use App\Policies\SaveraAdminPolicy;
use App\Services\CartService;
use App\Services\OrderStateMachine;
use App\Services\PhoneNormalizer;
use App\Services\SettingsRepository;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SaveraFixtures;
use Tests\TestCase;

/**
 * Coverage beyond the 39 scenarios that implementation requires (spec §9
 * footer + §4.4/§4.6/§4.8/§4.9/§10.11 defined tests).
 */
class ExtraCoverageTest extends TestCase
{
    use RefreshDatabase;
    use SaveraFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSavera();
    }

    public function test_tax_unconfigured_refuses_confirm_no_zero_tax_order(): void
    {
        $settings = app(SettingsRepository::class);
        $settings->set('prices_include_tax', null);
        $settings->set('tax_rate', null);

        $variant = $this->makeVariant($this->makeProduct());
        [$cartId, $token] = $this->guestCartWith([$variant->id => 1]);
        $fingerprint = $this->quoteFingerprint($cartId, $token);

        $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/checkout/confirm', $this->confirmPayload($cartId, $fingerprint))
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'TAX_NOT_CONFIGURED')
            ->assertJsonPath('error.message_ar', 'الضريبة محتاجة تأكيد العميل');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_confirm_without_recorded_consent_rejected(): void
    {
        $variant = $this->makeVariant($this->makeProduct());
        [$cartId, $token] = $this->guestCartWith([$variant->id => 1]);
        $fingerprint = $this->quoteFingerprint($cartId, $token);

        $payload = $this->confirmPayload($cartId, $fingerprint, [
            'consent' => ['consented' => false, 'consent_text_version' => 'fixture-consent-v1'],
        ]);
        $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/checkout/confirm', $payload)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'CONSENT_REQUIRED');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_tax_snapshot_and_line_tax_sum(): void
    {
        $variant = $this->makeVariant($this->makeProduct());
        [$cartId, $token] = $this->guestCartWith([$variant->id => 3]);
        $fingerprint = $this->quoteFingerprint($cartId, $token);

        $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/checkout/confirm', $this->confirmPayload($cartId, $fingerprint))
            ->assertCreated();

        $order = Order::query()->with('items')->first();
        $this->assertSame('exclusive', $order->tax_mode);
        $this->assertSame('0.1000', (string) $order->tax_rate_snapshot);
        $lineTaxSum = $order->items->sum(fn ($item) => (float) $item->tax_amount);
        $this->assertEqualsWithDelta((float) $order->tax_amount, $lineTaxSum, 0.001);
    }

    public function test_phone_normalisation_same_hash_all_forms(): void
    {
        $hashes = array_map(
            fn ($phone) => PhoneNormalizer::hash($phone),
            ['01550000000', '+201550000000', '00201550000000', '+20 155 000 0000']
        );
        $this->assertCount(1, array_unique($hashes));
        $this->assertSame('+201550000000', PhoneNormalizer::toE164('01550000000'));
    }

    public function test_coupon_once_per_guest_phone_enforced(): void
    {
        $variant = $this->makeVariant($this->makeProduct(), ['stock_quantity' => 10]);
        $this->makeCoupon(['code' => 'ONCE10', 'per_customer_limit' => 1]);

        foreach (['01550000000', '+201550000000'] as $index => $phone) {
            [$cartId, $token] = $this->guestCartWith([$variant->id => 1]);
            $this->withHeader('X-Cart-Token', $token)
                ->postJson("/api/v1/carts/{$cartId}/coupon", ['code' => 'ONCE10'])->assertOk();
            $fingerprint = $this->quoteFingerprint($cartId, $token);
            $payload = $this->confirmPayload($cartId, $fingerprint);
            $payload['customer']['phone'] = $phone;

            $response = $this->withHeader('X-Cart-Token', $token)
                ->postJson('/api/v1/checkout/confirm', $payload);
            if ($index === 0) {
                $response->assertCreated();
            } else {
                $response->assertStatus(422)
                    ->assertJsonPath('error.code', 'COUPON_CUSTOMER_LIMIT_REACHED');
            }
        }
        $this->assertSame(1, CouponRedemption::query()->count());
    }

    public function test_stock_movements_append_only_at_database_level(): void
    {
        $variant = $this->makeVariant($this->makeProduct());
        $movement = StockMovement::query()->create([
            'variant_id' => $variant->id,
            'delta' => 5,
            'reason' => 'manual_adjustment',
            'note' => 'fixture',
            'created_at' => now(),
        ]);

        // Raw query-builder writes bypass Eloquent events; the DB trigger
        // must still refuse (spec §4.4).
        try {
            \Illuminate\Support\Facades\DB::table('stock_movements')
                ->where('id', $movement->id)->update(['delta' => 999]);
            $this->fail('UPDATE on stock_movements must be refused by the database');
        } catch (QueryException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }

        try {
            \Illuminate\Support\Facades\DB::table('stock_movements')
                ->where('id', $movement->id)->delete();
            $this->fail('DELETE on stock_movements must be refused by the database');
        } catch (QueryException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }
    }

    public function test_expired_guest_cart_replaced_and_cleaned(): void
    {
        $variant = $this->makeVariant($this->makeProduct());
        [$cartId, $token] = $this->guestCartWith([$variant->id => 1]);
        \App\Models\Cart::query()->where('public_id', $cartId)
            ->update(['expires_at' => now()->subDay()]);

        $response = $this->withHeader('X-Cart-Token', $token)
            ->getJson("/api/v1/carts/{$cartId}")->assertOk();
        $this->assertNotSame($cartId, $response->json('data.cart_id'));
        $this->assertContains('CART_EXPIRED_REPLACED', array_column($response->json('data.notices'), 'code'));
        $this->assertNotEmpty($response->json('guest_token'));

        $cleaned = app(CartService::class)->cleanupExpiredGuestCarts();
        $this->assertGreaterThanOrEqual(1, $cleaned);
    }

    public function test_admin_staff_permission_split(): void
    {
        $policy = new SaveraAdminPolicy();
        $admin = $this->makeUser('admin');
        $staff = $this->makeUser('staff');
        $customer = $this->makeUser('customer');

        $this->assertTrue($policy->changePrices($admin));
        $this->assertFalse($policy->changePrices($staff));
        $this->assertFalse($policy->manageOffersAndCoupons($staff));
        $this->assertFalse($policy->manageSettings($staff));
        $this->assertTrue($policy->manageOrders($staff));
        $this->assertTrue($policy->adjustStock($staff));
        $this->assertFalse($policy->delete($staff));
        $this->assertFalse($policy->viewAny($customer));
    }

    public function test_order_state_transitions_and_cancel_returns_stock(): void
    {
        $variant = $this->makeVariant($this->makeProduct(), ['stock_quantity' => 2]);
        [$cartId, $token] = $this->guestCartWith([$variant->id => 2]);
        $fingerprint = $this->quoteFingerprint($cartId, $token);
        $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/checkout/confirm', $this->confirmPayload($cartId, $fingerprint))
            ->assertCreated();
        $this->assertSame(0, $variant->fresh()->stock_quantity);

        $order = Order::query()->first();
        $machine = app(OrderStateMachine::class);

        // Illegal jump is refused.
        try {
            $machine->transition($order, 'delivered');
            $this->fail('pending_confirmation -> delivered must be refused');
        } catch (\App\Exceptions\SaveraApiException $e) {
            $this->assertSame('INVALID_ORDER_TRANSITION', $e->errorCode);
        }

        $machine->transition($order, 'cancelled');
        $this->assertSame(2, $variant->fresh()->stock_quantity, 'cancel returns stock');
        $this->assertDatabaseHas('stock_movements', ['reason' => 'return', 'order_id' => $order->id]);
    }

    public function test_missing_client_inputs_stay_flagged_not_defaulted(): void
    {
        $settings = app(SettingsRepository::class);
        foreach (SettingsRepository::MISSING_CLIENT_INPUT_KEYS as $key) {
            if (in_array($key, ['guest_cart_ttl_days', 'stock_reservation_ttl_minutes',
                'prices_include_tax', 'tax_rate', 'privacy_consent_text_version'], true)) {
                continue; // fixture-set in setUpSavera
            }
            $this->assertNull($settings->get($key), "{$key} must stay null until supplied");
        }
        $this->assertNull($settings->get('brand_whatsapp_number'));
        $this->assertNull($settings->get('customer_data_retention_days'));
    }
}
