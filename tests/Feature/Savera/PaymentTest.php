<?php

namespace Tests\Feature\Savera;

use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SaveraFixtures;
use Tests\TestCase;

/** AC-PAY-01..05. No gateway exists in Phase 01; nothing may claim "paid". */
class PaymentTest extends TestCase
{
    use RefreshDatabase;
    use SaveraFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSavera();
    }

    private function confirmedOrder(): array
    {
        $variant = $this->makeVariant($this->makeProduct());
        [$cartId, $token] = $this->guestCartWith([$variant->id => 1]);
        $fingerprint = $this->quoteFingerprint($cartId, $token);
        $response = $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/checkout/confirm', $this->confirmPayload($cartId, $fingerprint))
            ->assertCreated();

        return [$response->json('data'), $variant];
    }

    public function test_AC_PAY_01_no_fake_payment_success(): void
    {
        [$order] = $this->confirmedOrder();

        $this->assertSame('pending_confirmation', $order['status']);
        $this->assertSame('unpaid', $order['payment_status']);
        $this->assertNotEmpty($order['next_step_ar'], 'next step is written, not implied');
        $this->assertStringNotContainsString('تم الدفع', json_encode($order, JSON_UNESCAPED_UNICODE));
    }

    public function test_AC_PAY_02_forged_callback_rejected(): void
    {
        config(['savera.payment_callback_secret' => 'fixture-secret']);
        [$order] = $this->confirmedOrder();

        $body = json_encode([
            'provider_event_id' => 'evt-forged-1',
            'event_type' => 'payment_succeeded',
            'order_public_id' => $order['public_id'],
        ]);

        $this->call('POST', '/api/v1/payments/callback/fixture-provider', [], [], [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SAVERA_SIGNATURE' => 'forged'], $body)
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'INVALID_SIGNATURE');

        $this->assertSame('unpaid', Order::query()->first()->payment_status, 'no state change');
        $this->assertDatabaseHas('payment_events', [
            'provider_event_id' => 'evt-forged-1',
            'signature_valid' => false,
        ]);
    }

    public function test_AC_PAY_03_callback_replay_idempotent(): void
    {
        config(['savera.payment_callback_secret' => 'fixture-secret']);
        // Known shipping so a final grand_total exists; payment_succeeded
        // must carry that exact amount (panel5 amount verification).
        $zone = \App\Models\ShippingZone::query()->create([
            'name_ar' => 'القاهرة الكبرى', 'governorates' => ['القاهرة'], 'status' => 'active',
        ]);
        \App\Models\ShippingRate::query()->create(['zone_id' => $zone->id, 'amount' => '50.00']);
        [$order, $variant] = $this->confirmedOrder();
        $stockAfterOrder = $variant->fresh()->stock_quantity;

        $body = json_encode([
            'provider_event_id' => 'evt-valid-1',
            'event_type' => 'payment_succeeded',
            'order_public_id' => $order['public_id'],
            'amount' => $order['grand_total'],
            'currency' => 'EGP',
        ]);
        $signature = hash_hmac('sha256', $body, 'fixture-secret');

        foreach ([1, 2] as $attempt) {
            $this->call('POST', '/api/v1/payments/callback/fixture-provider', [], [], [],
                ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SAVERA_SIGNATURE' => $signature], $body)
                ->assertOk();
        }

        $this->assertSame('paid', Order::query()->first()->payment_status);
        $this->assertSame($stockAfterOrder, $variant->fresh()->stock_quantity, 'no double stock deduction');
        $this->assertDatabaseCount('payment_events', 1);
    }

    public function test_AC_PAY_04_client_cannot_change_order_state_or_amount(): void
    {
        [$order] = $this->confirmedOrder();

        // No client mutation route exists; attempts 404/405 and change nothing.
        $this->patchJson("/api/v1/orders/{$order['public_id']}", ['status' => 'delivered'])
            ->assertStatus(405);
        $this->postJson("/api/v1/orders/{$order['public_id']}/status", ['status' => 'confirmed'])
            ->assertStatus(404);

        $fresh = Order::query()->first();
        $this->assertSame('pending_confirmation', $fresh->status);

        // Another customer's order reads as plain not-found.
        $this->getJson("/api/v1/orders/{$order['public_id']}")->assertStatus(404);
    }

    public function test_AC_PAY_05_unknown_shipping_not_invented(): void
    {
        $variant = $this->makeVariant($this->makeProduct());
        [$cartId, $token] = $this->guestCartWith([$variant->id => 1]);

        $quote = $this->withHeader('X-Cart-Token', $token)
            ->postJson("/api/v1/carts/{$cartId}/quote")->assertOk()->json('data');
        $this->assertNull($quote['shipping_amount']);
        $this->assertSame('يتحدد بعد التأكيد', $quote['shipping_text']);
        $this->assertNull($quote['grand_total']);
        $this->assertFalse($quote['grand_total_is_final']);
        $this->assertSame(
            'الإجمالي لا يشمل الشحن، والشحن يتحدد بعد التأكيد، والمبلغ ليس نهائيًا',
            $quote['grand_total_text']
        );

        $order = $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/checkout/confirm', $this->confirmPayload($cartId, $quote['fingerprint']))
            ->assertCreated()->json('data');
        $this->assertNull($order['shipping_amount']);
        $this->assertNull($order['grand_total']);
        $this->assertFalse($order['grand_total_is_final']);
        $this->assertDatabaseHas('orders', ['shipping_amount' => null, 'grand_total' => null]);
    }
}
