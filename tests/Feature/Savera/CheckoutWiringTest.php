<?php

namespace Tests\Feature\Savera;

use App\Models\Order;
use App\Models\ShippingRate;
use App\Models\ShippingZone;
use App\Services\PhoneNormalizer;
use App\Services\SettingsRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\SaveraFixtures;
use Tests\TestCase;

/**
 * Checkout-wiring slice: payment/delivery method selection at
 * checkout-confirm + provider-scoped payment idempotency keys
 * (migration 000013).
 *
 * Defined-not-run locally (no PHP in the authoring environment); run on
 * Jody/CI MySQL before any gate claim. Every amount/rate/address below
 * is a TEST FIXTURE recorded explicitly through settings/database —
 * never a client value, never a real fee, place, or account detail.
 * Fixture math: variant P=200.00, exclusive tax 10% => net 200.00,
 * tax 20.00; final grand total = 220.00 + recorded fulfilment amount.
 */
class CheckoutWiringTest extends TestCase
{
    use RefreshDatabase;
    use SaveraFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSavera();
    }

    private function enableCod(): void
    {
        app(SettingsRepository::class)->set('payment_cod_enabled', true);
    }

    private function enableManual(bool $withInstructions = true): void
    {
        $settings = app(SettingsRepository::class);
        $settings->set('payment_manual_enabled', true);
        if ($withInstructions) {
            $settings->set('payment_manual_instructions_ar', 'تعليمات تحويل تجريبية للاختبار فقط');
        }
    }

    /** Pickup available with a recorded fixture place; amount only when given. */
    private function enablePickup(?string $amount = null): void
    {
        $settings = app(SettingsRepository::class);
        $settings->set('pickup_enabled', true);
        $settings->set('pickup_label_ar', 'نقطة استلام تجريبية');
        $settings->set('pickup_address_ar', 'عنوان تجريبي للاختبار');
        if ($amount !== null) {
            $settings->set('pickup_amount', $amount);
        }
    }

    /** Quote through the API with explicit parameters. Returns quote data. */
    private function quoteWith(string $cartId, string $token, array $params = []): array
    {
        return $this->withHeader('X-Cart-Token', $token)
            ->postJson("/api/v1/carts/{$cartId}/quote", $params)
            ->assertOk()->json('data');
    }

    private function confirmWith(string $cartId, string $token, string $fingerprint, array $overrides = [])
    {
        return $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/checkout/confirm',
                $this->confirmPayload($cartId, $fingerprint, $overrides));
    }

    private function cartWithOneVariant(): array
    {
        $variant = $this->makeVariant($this->makeProduct());
        [$cartId, $token] = $this->guestCartWith([$variant->id => 1]);

        return [$variant, $cartId, $token];
    }

    public function test_cod_delivery_selection_persisted_total_not_final_no_intent_created(): void
    {
        $this->enableCod();
        [, $cartId, $token] = $this->cartWithOneVariant();
        // No recorded shipping rate: delivery amount stays unknown.
        $quote = $this->quoteWith($cartId, $token, ['delivery_method' => 'delivery']);
        $this->assertSame('delivery', $quote['delivery_method']);
        $this->assertNull($quote['shipping_amount']);
        $this->assertNull($quote['grand_total']);
        $this->assertFalse($quote['grand_total_is_final']);

        $order = $this->confirmWith($cartId, $token, $quote['fingerprint'], [
            'payment_method' => 'cod',
            'delivery_method' => 'delivery',
        ])->assertCreated()->json('data');

        $this->assertSame('cod', $order['payment_method']);
        $this->assertSame('delivery', $order['delivery_method']);
        $this->assertSame('unpaid', $order['payment_status'],
            'selection is recorded, not charged');
        $this->assertNull($order['shipping_amount']);
        $this->assertNull($order['grand_total']);
        $this->assertFalse($order['grand_total_is_final']);
        $this->assertDatabaseCount('payments', 0);

        // Intent creation is still refused while the total is not final,
        // even though a payment method was selected at confirm.
        $this->withHeader('X-Order-Phone', '01550000000')
            ->postJson("/api/v1/orders/{$order['public_id']}/payments", ['method' => 'cod'])
            ->assertStatus(422)->assertJsonPath('error.code', 'PAYMENT_AMOUNT_NOT_FINAL');
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_unavailable_payment_method_refused_at_confirm_no_order(): void
    {
        // COD placeholder stays disabled until operations enable it.
        [, $cartId, $token] = $this->cartWithOneVariant();
        $fingerprint = $this->quoteFingerprint($cartId, $token);

        $this->confirmWith($cartId, $token, $fingerprint, [
            'payment_method' => 'cod',
            'delivery_method' => 'delivery',
        ])->assertStatus(422)->assertJsonPath('error.code', 'PAYMENT_METHOD_UNAVAILABLE');

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_unknown_payment_method_refused_at_confirm_no_order(): void
    {
        $this->enableCod();
        [, $cartId, $token] = $this->cartWithOneVariant();
        $fingerprint = $this->quoteFingerprint($cartId, $token);

        // A client-supplied string cannot invent a provider.
        $this->confirmWith($cartId, $token, $fingerprint, [
            'payment_method' => 'some-gateway',
            'delivery_method' => 'delivery',
        ])->assertStatus(422)->assertJsonPath('error.code', 'PAYMENT_METHOD_UNKNOWN');

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_manual_selection_requires_recorded_instructions_then_persists(): void
    {
        $this->enableManual(withInstructions: false);
        [, $cartId, $token] = $this->cartWithOneVariant();
        $fingerprint = $this->quoteFingerprint($cartId, $token);

        $this->confirmWith($cartId, $token, $fingerprint, [
            'payment_method' => 'manual',
            'delivery_method' => 'delivery',
        ])->assertStatus(422)->assertJsonPath('error.code', 'PAYMENT_METHOD_UNAVAILABLE');
        $this->assertDatabaseCount('orders', 0);

        // Once operations record instructions, the same cart confirms.
        $this->enableManual();
        $order = $this->confirmWith($cartId, $token, $fingerprint, [
            'payment_method' => 'manual',
            'delivery_method' => 'delivery',
        ])->assertCreated()->json('data');

        $this->assertSame('manual', $order['payment_method']);
        $this->assertSame('unpaid', $order['payment_status']);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_pickup_unavailable_refused_at_quote_and_confirm(): void
    {
        $this->enableCod();
        // Enabled flag without a recorded place: still unavailable.
        app(SettingsRepository::class)->set('pickup_enabled', true);
        [, $cartId, $token] = $this->cartWithOneVariant();

        $this->withHeader('X-Cart-Token', $token)
            ->postJson("/api/v1/carts/{$cartId}/quote", ['delivery_method' => 'pickup'])
            ->assertStatus(422)->assertJsonPath('error.code', 'DELIVERY_METHOD_UNAVAILABLE');

        $fingerprint = $this->quoteFingerprint($cartId, $token);
        $this->confirmWith($cartId, $token, $fingerprint, [
            'payment_method' => 'cod',
            'delivery_method' => 'pickup',
        ])->assertStatus(422)->assertJsonPath('error.code', 'DELIVERY_METHOD_UNAVAILABLE');

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_pickup_unknown_amount_stays_not_final_and_intent_refused(): void
    {
        $this->enableCod();
        $this->enablePickup(); // place recorded, amount not: never assumed free
        [, $cartId, $token] = $this->cartWithOneVariant();

        $quote = $this->quoteWith($cartId, $token, ['delivery_method' => 'pickup']);
        $this->assertSame('pickup', $quote['delivery_method']);
        $this->assertNull($quote['shipping_amount']);
        $this->assertSame('pending_confirmation', $quote['shipping_status']);
        $this->assertNull($quote['grand_total']);
        $this->assertFalse($quote['grand_total_is_final']);

        $order = $this->confirmWith($cartId, $token, $quote['fingerprint'], [
            'payment_method' => 'cod',
            'delivery_method' => 'pickup',
        ])->assertCreated()->json('data');

        $this->assertSame('pickup', $order['delivery_method']);
        $this->assertNull($order['shipping_amount'], 'pickup is not assumed free');
        $this->assertNull($order['grand_total']);
        $this->assertFalse($order['grand_total_is_final']);

        $this->withHeader('X-Order-Phone', '01550000000')
            ->postJson("/api/v1/orders/{$order['public_id']}/payments", ['method' => 'cod'])
            ->assertStatus(422)->assertJsonPath('error.code', 'PAYMENT_AMOUNT_NOT_FINAL');
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_pickup_explicit_zero_is_free_confirmed_final_and_admin_only_paid(): void
    {
        $this->enableCod();
        $this->enablePickup('0.00'); // explicit recorded zero = free policy
        [, $cartId, $token] = $this->cartWithOneVariant();

        $quote = $this->quoteWith($cartId, $token, ['delivery_method' => 'pickup']);
        $this->assertSame('0.00', $quote['shipping_amount']);
        $this->assertSame('free_confirmed', $quote['shipping_status']);
        $this->assertSame('220.00', $quote['grand_total']);
        $this->assertTrue($quote['grand_total_is_final']);

        $order = $this->confirmWith($cartId, $token, $quote['fingerprint'], [
            'payment_method' => 'cod',
            'delivery_method' => 'pickup',
        ])->assertCreated()->json('data');
        $this->assertSame('0.00', $order['shipping_amount']);
        $this->assertSame('220.00', $order['grand_total']);
        $this->assertTrue($order['grand_total_is_final']);

        // Final total opens intent creation for the selected method.
        $paymentId = $this->withHeader('X-Order-Phone', '01550000000')
            ->postJson("/api/v1/orders/{$order['public_id']}/payments", ['method' => 'cod'])
            ->assertCreated()->assertJsonPath('data.amount', '220.00')
            ->json('data.id');

        // Status transitions remain admin-only (staff included in refusal).
        $url = "/api/v1/admin/orders/{$order['public_id']}/payments/{$paymentId}/transition";
        $this->actingAs($this->makeUser('staff'))->postJson($url, ['to' => 'paid'])
            ->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');
        $this->actingAs($this->makeUser('admin'))->postJson($url, ['to' => 'paid'])
            ->assertOk()->assertJsonPath('data.status', 'paid');
    }

    public function test_pickup_recorded_amount_priced_into_final_total(): void
    {
        $this->enableCod();
        $this->enablePickup('30.00'); // fixture amount, recorded explicitly
        [, $cartId, $token] = $this->cartWithOneVariant();

        $quote = $this->quoteWith($cartId, $token, ['delivery_method' => 'pickup']);
        $this->assertSame('30.00', $quote['shipping_amount']);
        $this->assertSame('quoted', $quote['shipping_status']);
        $this->assertSame('250.00', $quote['grand_total']);

        $order = $this->confirmWith($cartId, $token, $quote['fingerprint'], [
            'payment_method' => 'cod',
            'delivery_method' => 'pickup',
        ])->assertCreated()->json('data');

        $this->assertSame('30.00', $order['shipping_amount']);
        $this->assertSame('quoted', $order['shipping_status']);
        $this->assertSame('250.00', $order['grand_total']);
        $this->assertTrue($order['grand_total_is_final']);
    }

    public function test_delivery_recorded_rate_priced_and_selection_persisted(): void
    {
        $this->enableCod();
        $zone = ShippingZone::query()->create([
            'name_ar' => 'القاهرة الكبرى', 'name_en' => 'Greater Cairo',
            'governorates' => ['القاهرة'], 'status' => 'active',
        ]);
        ShippingRate::query()->create(['zone_id' => $zone->id, 'amount' => '50.00']);
        [, $cartId, $token] = $this->cartWithOneVariant();

        $quote = $this->quoteWith($cartId, $token, [
            'governorate' => 'القاهرة', 'delivery_method' => 'delivery',
        ]);
        $this->assertSame('50.00', $quote['shipping_amount']);
        $this->assertSame('270.00', $quote['grand_total']);
        $this->assertTrue($quote['grand_total_is_final']);

        $order = $this->confirmWith($cartId, $token, $quote['fingerprint'], [
            'payment_method' => 'cod',
            'delivery_method' => 'delivery',
        ])->assertCreated()->json('data');

        $this->assertSame('delivery', $order['delivery_method']);
        $this->assertSame('50.00', $order['shipping_amount']);
        $this->assertSame('270.00', $order['grand_total']);
    }

    public function test_omitted_selection_keeps_legacy_nulls_and_still_confirms(): void
    {
        // Nothing enabled: no payment driver, no pickup. The legacy
        // no-selection confirm must keep working exactly as before.
        [, $cartId, $token] = $this->cartWithOneVariant();
        $fingerprint = $this->quoteFingerprint($cartId, $token);

        $order = $this->confirmWith($cartId, $token, $fingerprint)
            ->assertCreated()->json('data');

        $this->assertNull($order['payment_method'], 'null = not recorded, never guessed');
        $this->assertNull($order['delivery_method']);
        $this->assertSame('unpaid', $order['payment_status']);
    }

    public function test_client_money_rejected_with_selection(): void
    {
        $this->enableCod();
        $this->enablePickup('0.00');
        [, $cartId, $token] = $this->cartWithOneVariant();
        $quote = $this->quoteWith($cartId, $token, ['delivery_method' => 'pickup']);

        $this->confirmWith($cartId, $token, $quote['fingerprint'], [
            'payment_method' => 'cod',
            'delivery_method' => 'pickup',
            'shipping_amount' => '0.00',
        ])->assertStatus(422)->assertJsonPath('error.code', 'PRICE_MISMATCH');

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_invalid_delivery_method_is_a_validation_error(): void
    {
        [, $cartId, $token] = $this->cartWithOneVariant();
        $fingerprint = $this->quoteFingerprint($cartId, $token);

        $this->confirmWith($cartId, $token, $fingerprint, [
            'delivery_method' => 'drone',
        ])->assertStatus(422)->assertJsonValidationErrors(['delivery_method']);

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_confirm_replay_binds_selection_and_survives_method_disable(): void
    {
        $this->enableCod();
        [, $cartId, $token] = $this->cartWithOneVariant();
        $fingerprint = $this->quoteFingerprint($cartId, $token);
        $key = (string) Str::uuid();
        $payload = [
            'idempotency_key' => $key,
            'payment_method' => 'cod',
            'delivery_method' => 'delivery',
        ];

        $first = $this->confirmWith($cartId, $token, $fingerprint, $payload)
            ->assertCreated()->json('data');

        // Operations disable COD after the order: an identical retry
        // still returns the original order (availability is not
        // re-checked on replay; the selection is already recorded).
        app(SettingsRepository::class)->set('payment_cod_enabled', false);
        $retry = $this->confirmWith($cartId, $token, $fingerprint, $payload)
            ->assertCreated()->assertHeader('X-Idempotency-Replayed', 'true')
            ->json('data');
        $this->assertSame($first['order_number'], $retry['order_number']);

        // Same key with a different selection is a different payload.
        $this->confirmWith($cartId, $token, $fingerprint, [
            'idempotency_key' => $key,
            'payment_method' => 'manual',
            'delivery_method' => 'delivery',
        ])->assertStatus(409)->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED');

        $this->assertDatabaseCount('orders', 1);
    }

    public function test_pre_wiring_order_replays_on_identical_no_selection_retry(): void
    {
        [, $cartId, $token] = $this->cartWithOneVariant();
        $fingerprint = $this->quoteFingerprint($cartId, $token);
        $key = (string) Str::uuid();
        $payload = ['idempotency_key' => $key];

        $first = $this->confirmWith($cartId, $token, $fingerprint, $payload)
            ->assertCreated()->json('data');

        // Simulate an order confirmed before this slice: its stored
        // payload hash has no selection fields. An identical retry
        // after deploy must replay it, not 409 on the format change.
        $legacyHash = hash('sha256', json_encode([
            'cart_id' => $cartId,
            'quote_fingerprint' => $fingerprint,
            'name' => 'عميل تجريبي',
            'phone' => PhoneNormalizer::toE164('01550000000'),
            'email' => null,
            'address_text' => null,
            'governorate' => 'القاهرة',
            'consent_text_version' => 'fixture-consent-v1',
        ], JSON_UNESCAPED_UNICODE));
        Order::query()->where('public_id', $first['public_id'])
            ->update(['idempotency_payload_hash' => $legacyHash]);

        $retry = $this->confirmWith($cartId, $token, $fingerprint, $payload)
            ->assertCreated()->assertHeader('X-Idempotency-Replayed', 'true')
            ->json('data');
        $this->assertSame($first['order_number'], $retry['order_number']);
        $this->assertDatabaseCount('orders', 1);
    }

    public function test_fingerprint_binds_delivery_method(): void
    {
        $this->enableCod();
        $this->enablePickup('0.00');
        [, $cartId, $token] = $this->cartWithOneVariant();
        $pickupQuote = $this->quoteWith($cartId, $token, ['delivery_method' => 'pickup']);

        // A pickup quote cannot confirm as delivery: the fingerprint
        // covers the effective method, so this refreshes via
        // PRICE_CHANGED instead of silently switching fulfilment.
        $this->confirmWith($cartId, $token, $pickupQuote['fingerprint'], [
            'payment_method' => 'cod',
            'delivery_method' => 'delivery',
        ])->assertStatus(409)->assertJsonPath('error.code', 'PRICE_CHANGED');
        $this->assertDatabaseCount('orders', 0);

        $order = $this->confirmWith($cartId, $token, $pickupQuote['fingerprint'], [
            'payment_method' => 'cod',
            'delivery_method' => 'pickup',
        ])->assertCreated()->json('data');
        $this->assertSame('pickup', $order['delivery_method']);
    }

    public function test_payment_key_same_key_different_provider_no_collision(): void
    {
        $this->enableCod();
        $this->enableManual();
        $order = $this->makeOrder();
        $key = (string) Str::uuid();

        $codId = $this->withHeader('X-Order-Phone', '01550000000')
            ->postJson("/api/v1/orders/{$order->public_id}/payments",
                ['method' => 'cod', 'idempotency_key' => $key])
            ->assertCreated()->json('data.id');

        // Same key string under another provider is a different key
        // namespace (migration 000013): separate intent, no 409.
        $manualId = $this->withHeader('X-Order-Phone', '01550000000')
            ->postJson("/api/v1/orders/{$order->public_id}/payments",
                ['method' => 'manual', 'idempotency_key' => $key])
            ->assertCreated()->json('data.id');

        $this->assertNotSame($codId, $manualId);
        $this->assertDatabaseHas('payments', [
            'id' => $codId, 'provider' => 'cod', 'idempotency_key' => $key,
        ]);
        $this->assertDatabaseHas('payments', [
            'id' => $manualId, 'provider' => 'manual', 'idempotency_key' => $key,
        ]);
        $this->assertDatabaseCount('payments', 2);
    }

    public function test_payment_key_same_provider_same_payload_is_idempotent(): void
    {
        $this->enableCod();
        $order = $this->makeOrder();
        $key = (string) Str::uuid();

        $first = $this->withHeader('X-Order-Phone', '01550000000')
            ->postJson("/api/v1/orders/{$order->public_id}/payments",
                ['method' => 'cod', 'idempotency_key' => $key])
            ->assertCreated()->json('data.id');

        $this->withHeader('X-Order-Phone', '01550000000')
            ->postJson("/api/v1/orders/{$order->public_id}/payments",
                ['method' => 'cod', 'idempotency_key' => $key])
            ->assertOk()->assertJsonPath('data.id', $first);

        $this->assertDatabaseCount('payments', 1);
    }

    public function test_payment_key_same_provider_different_payload_conflicts(): void
    {
        $this->enableCod();
        $firstOrder = $this->makeOrder();
        $secondOrder = $this->makeOrder();
        $key = (string) Str::uuid();

        $this->withHeader('X-Order-Phone', '01550000000')
            ->postJson("/api/v1/orders/{$firstOrder->public_id}/payments",
                ['method' => 'cod', 'idempotency_key' => $key])
            ->assertCreated();

        // Same provider + same key + different order = different
        // payload: 409, never the first order's payment and never a
        // silent second payment under the reused key.
        $this->withHeader('X-Order-Phone', '01550000000')
            ->postJson("/api/v1/orders/{$secondOrder->public_id}/payments",
                ['method' => 'cod', 'idempotency_key' => $key])
            ->assertStatus(409)->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED');

        $this->assertDatabaseCount('payments', 1);
        $this->assertDatabaseMissing('payments', ['order_id' => $secondOrder->id]);
    }
}
