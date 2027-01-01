<?php

namespace Tests\Feature\Savera;

use App\Models\CouponRedemption;
use App\Models\Order;
use App\Models\ShippingRate;
use App\Models\ShippingZone;
use App\Models\StockMovement;
use App\Services\OrderStateMachine;
use App\Services\SettingsRepository;
use Database\Seeders\SaveraSettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\SaveraFixtures;
use Tests\TestCase;

/**
 * Panel5 backend P0 regressions. Defined, NOT run in the authoring env
 * (no PHP): CI is the execution proof. Each test names the defect it
 * guards so a failure points at the panel finding, not just a line.
 */
class Panel5BackendTest extends TestCase
{
    use RefreshDatabase;
    use SaveraFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSavera();
    }

    private function confirmGuest(array $variantQuantities, array $overrides = []): array
    {
        [$cartId, $token] = $this->guestCartWith($variantQuantities);
        $fingerprint = $this->quoteFingerprint($cartId, $token);
        $payload = $this->confirmPayload($cartId, $fingerprint, $overrides);
        $response = $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/checkout/confirm', $payload);

        return [$response, $cartId, $token, $payload];
    }

    public function test_converted_cart_cannot_be_reused_or_refilled(): void
    {
        $variant = $this->makeVariant($this->makeProduct(), ['stock_quantity' => 5]);
        [$response, $cartId, $token] = $this->confirmGuest([$variant->id => 1]);
        $response->assertCreated();

        // Refill attempt on the converted cart is refused.
        $this->withHeader('X-Cart-Token', $token)
            ->postJson("/api/v1/carts/{$cartId}/items", ['variant_id' => $variant->id, 'quantity' => 1])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'CART_NOT_ACTIVE');

        // A brand-new idempotency key on the converted cart is refused too
        // (only the original key may replay, covered by AC-API-04).
        $payload = $this->confirmPayload($cartId, 'any-fingerprint', [
            'idempotency_key' => (string) Str::uuid(),
        ]);
        $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/checkout/confirm', $payload)
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'CART_NOT_ACTIVE');

        $this->assertSame(1, Order::query()->count());
        $this->assertSame(4, $variant->fresh()->stock_quantity, 'stock deducted once');
    }

    public function test_idempotency_key_is_owner_scoped_not_global(): void
    {
        $variant = $this->makeVariant($this->makeProduct(), ['stock_quantity' => 10]);
        $sharedKey = (string) Str::uuid();

        [$first] = $this->confirmGuest([$variant->id => 1], ['idempotency_key' => $sharedKey]);
        $first->assertCreated();
        $firstOrderNumber = $first->json('data.order_number');

        // A different guest (different cart) reusing the same key gets
        // their OWN order — never the first customer's order disclosed.
        [$second] = $this->confirmGuest([$variant->id => 2], ['idempotency_key' => $sharedKey]);
        $second->assertCreated();
        $this->assertNotSame($firstOrderNumber, $second->json('data.order_number'));
        $this->assertSame(2, Order::query()->count());
    }

    public function test_same_key_different_payload_is_409_not_silent_replay(): void
    {
        $variant = $this->makeVariant($this->makeProduct(), ['stock_quantity' => 10]);
        [$response, $cartId, $token, $payload] = $this->confirmGuest([$variant->id => 1]);
        $response->assertCreated();

        $tampered = $payload;
        $tampered['customer']['phone'] = '01000000000';
        $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/checkout/confirm', $tampered)
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED');
        $this->assertSame(1, Order::query()->count());
    }

    public function test_idempotent_replay_is_flagged_with_header(): void
    {
        $variant = $this->makeVariant($this->makeProduct(), ['stock_quantity' => 5]);
        [$response, $cartId, $token, $payload] = $this->confirmGuest([$variant->id => 1]);
        $response->assertCreated()->assertHeaderMissing('X-Idempotency-Replayed');

        $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/checkout/confirm', $payload)
            ->assertCreated()
            ->assertHeader('X-Idempotency-Replayed', 'true');
    }

    public function test_double_cancel_restocks_exactly_once(): void
    {
        $variant = $this->makeVariant($this->makeProduct(), ['stock_quantity' => 2]);
        [$response] = $this->confirmGuest([$variant->id => 2]);
        $response->assertCreated();
        $this->assertSame(0, $variant->fresh()->stock_quantity);

        $order = Order::query()->first();
        $machine = app(OrderStateMachine::class);
        $machine->transition($order, 'cancelled');
        $this->assertSame(2, $variant->fresh()->stock_quantity);

        // Second cancel (the race loser) is rejected, stock untouched.
        try {
            $machine->transition($order->fresh(), 'cancelled');
            $this->fail('second cancel must be refused');
        } catch (\App\Exceptions\SaveraApiException $e) {
            $this->assertSame('INVALID_ORDER_TRANSITION', $e->errorCode);
        }
        $this->assertSame(2, $variant->fresh()->stock_quantity, 'no double restock');
        $this->assertSame(1, StockMovement::query()
            ->where('order_id', $order->id)->where('reason', 'return')->count());
    }

    public function test_consent_version_must_match_published_version(): void
    {
        $variant = $this->makeVariant($this->makeProduct());
        [$response] = $this->confirmGuest([$variant->id => 1], [
            'consent' => ['consented' => true, 'consent_text_version' => 'some-old-version'],
        ]);
        $response->assertStatus(409)
            ->assertJsonPath('error.code', 'CONSENT_VERSION_MISMATCH');
        $this->assertSame(0, Order::query()->count());
    }

    public function test_coupon_per_customer_limit_above_one_allows_second_redemption(): void
    {
        $variant = $this->makeVariant($this->makeProduct(), ['stock_quantity' => 10]);
        $this->makeCoupon(['code' => 'TWICE10', 'per_customer_limit' => 2]);

        foreach ([1, 2, 3] as $attempt) {
            [$cartId, $token] = $this->guestCartWith([$variant->id => 1]);
            $this->withHeader('X-Cart-Token', $token)
                ->postJson("/api/v1/carts/{$cartId}/coupon", ['code' => 'TWICE10'])->assertOk();
            $fingerprint = $this->quoteFingerprint($cartId, $token);
            $response = $this->withHeader('X-Cart-Token', $token)
                ->postJson('/api/v1/checkout/confirm', $this->confirmPayload($cartId, $fingerprint));
            if ($attempt <= 2) {
                $response->assertCreated();
            } else {
                $response->assertStatus(422)
                    ->assertJsonPath('error.code', 'COUPON_CUSTOMER_LIMIT_REACHED');
            }
        }
        $this->assertSame(2, CouponRedemption::query()->count());
    }

    public function test_settings_seeder_never_wipes_configured_values(): void
    {
        $settings = app(SettingsRepository::class);
        $settings->set('brand_whatsapp_number', '01000000000'); // fixture, not a client value
        $settings->set('coupon_min_basis', 'gross_before_offers');

        (new SaveraSettingsSeeder())->run();

        $this->assertSame('01000000000', $settings->get('brand_whatsapp_number'));
        $this->assertSame('gross_before_offers', $settings->get('coupon_min_basis'));
    }

    public function test_checkout_config_exposes_consent_version_and_readiness(): void
    {
        $this->getJson('/api/v1/checkout/config')->assertOk()
            ->assertJsonPath('data.consent_text_version', 'fixture-consent-v1')
            ->assertJsonPath('data.checkout_ready', true);
    }

    public function test_contact_message_producer_feeds_admin_inbox(): void
    {
        $this->postJson('/api/v1/contact-messages', [
            'name' => 'زائر تجريبي',
            'phone' => '01550000000',
            'body' => 'رسالة تجريبية',
        ])->assertCreated()->assertJsonPath('data.received', true);
        $this->assertDatabaseHas('contact_messages', ['body' => 'رسالة تجريبية']);

        // No reply channel = validation error, nothing stored.
        $this->postJson('/api/v1/contact-messages', [
            'name' => 'زائر', 'body' => 'من غير وسيلة رد',
        ])->assertStatus(422);
        $this->assertDatabaseCount('contact_messages', 1);
    }

    public function test_payment_amount_mismatch_and_poisoned_event_id(): void
    {
        config(['savera.payment_callback_secret' => 'fixture-secret']);
        // Known shipping so a final grand_total exists to verify against.
        $zone = ShippingZone::query()->create([
            'name_ar' => 'القاهرة الكبرى', 'governorates' => ['القاهرة'], 'status' => 'active',
        ]);
        ShippingRate::query()->create(['zone_id' => $zone->id, 'amount' => '50.00']);

        $variant = $this->makeVariant($this->makeProduct());
        [$response] = $this->confirmGuest([$variant->id => 1]);
        $response->assertCreated();
        $order = $response->json('data');
        $this->assertNotNull($order['grand_total']);

        $send = function (array $body, string $signature) {
            $raw = json_encode($body);

            return $this->call('POST', '/api/v1/payments/callback/fixture-provider', [], [], [],
                ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SAVERA_SIGNATURE' => $signature], $raw);
        };

        // 1) Forged attempt poisons the event id first.
        $forged = ['provider_event_id' => 'evt-poison-1', 'event_type' => 'payment_succeeded',
            'order_public_id' => $order['public_id'], 'amount' => $order['grand_total'], 'currency' => 'EGP'];
        $send($forged, 'forged')->assertStatus(401);
        $this->assertSame('unpaid', Order::query()->first()->payment_status);

        // 2) Legitimate callback with the SAME event id still processes,
        //    and the audit row carries the verified verdict.
        $raw = json_encode($forged);
        $send($forged, hash_hmac('sha256', $raw, 'fixture-secret'))->assertOk();
        $this->assertSame('paid', Order::query()->first()->payment_status);
        $this->assertDatabaseHas('payment_events', [
            'provider_event_id' => 'evt-poison-1', 'signature_valid' => true, 'result' => 'paid',
        ]);
    }

    public function test_payment_succeeded_with_wrong_amount_does_not_mark_paid(): void
    {
        config(['savera.payment_callback_secret' => 'fixture-secret']);
        $zone = ShippingZone::query()->create([
            'name_ar' => 'القاهرة الكبرى', 'governorates' => ['القاهرة'], 'status' => 'active',
        ]);
        ShippingRate::query()->create(['zone_id' => $zone->id, 'amount' => '50.00']);

        $variant = $this->makeVariant($this->makeProduct());
        [$response] = $this->confirmGuest([$variant->id => 1]);
        $order = $response->assertCreated()->json('data');

        $body = ['provider_event_id' => 'evt-wrong-amount', 'event_type' => 'payment_succeeded',
            'order_public_id' => $order['public_id'], 'amount' => '1.00', 'currency' => 'EGP'];
        $raw = json_encode($body);
        $this->call('POST', '/api/v1/payments/callback/fixture-provider', [], [], [],
            ['CONTENT_TYPE' => 'application/json',
             'HTTP_X_SAVERA_SIGNATURE' => hash_hmac('sha256', $raw, 'fixture-secret')], $raw)
            ->assertOk()->assertJsonPath('data.result', 'amount_mismatch');
        $this->assertSame('unpaid', Order::query()->first()->payment_status);
    }
}
