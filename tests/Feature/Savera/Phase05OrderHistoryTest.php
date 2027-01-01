<?php

namespace Tests\Feature\Savera;

use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Services\OrderStateMachine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\SaveraFixtures;
use Tests\TestCase;

/** PHASE 05: order status history recording + order-detail exposure. */
class Phase05OrderHistoryTest extends TestCase
{
    use RefreshDatabase;
    use SaveraFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSavera();
    }

    private function makeOrder(array $overrides = []): Order
    {
        return Order::query()->create(array_merge([
            'public_id' => (string) Str::uuid(),
            'order_number' => 'FIX-'.Str::random(8),
            'customer_name' => 'عميل تجريبي',
            'customer_phone' => '01550000000',
            'status' => 'pending_confirmation',
            'payment_status' => 'unpaid',
            'subtotal' => '200.00',
            'discount_total' => '0.00',
            'tax_amount' => '20.00',
            'tax_mode' => 'exclusive',
            'tax_rate_snapshot' => '0.1000',
            'shipping_amount' => null,
            'grand_total' => null,
            'currency' => 'EGP',
            'idempotency_key' => (string) Str::uuid(),
            'consent_text_version' => 'fixture-consent-v1',
            'consented_at' => now(),
            'placed_at' => now(),
        ], $overrides));
    }

    public function test_transition_records_history_with_actor_and_note(): void
    {
        $admin = $this->makeUser('admin');
        $order = $this->makeOrder();

        app(OrderStateMachine::class)->transition($order, 'confirmed', $admin->id, 'تم التأكيد تليفونيًا');

        $this->assertDatabaseHas('order_status_history', [
            'order_id' => $order->id,
            'from_status' => 'pending_confirmation',
            'to_status' => 'confirmed',
            'actor_user_id' => $admin->id,
            'note' => 'تم التأكيد تليفونيًا',
        ]);
    }

    public function test_failed_transition_records_no_history(): void
    {
        $order = $this->makeOrder();

        try {
            app(OrderStateMachine::class)->transition($order, 'delivered');
            $this->fail('invalid transition must throw');
        } catch (\App\Exceptions\SaveraApiException $e) {
            $this->assertSame('INVALID_ORDER_TRANSITION', $e->errorCode);
        }
        $this->assertSame(0, OrderStatusHistory::query()->count());
        $this->assertSame('pending_confirmation', $order->fresh()->status);
    }

    public function test_order_detail_exposes_history_without_actor_ids(): void
    {
        $owner = $this->makeUser();
        $order = $this->makeOrder(['user_id' => $owner->id]);
        OrderStatusHistory::record($order, null, 'pending_confirmation', $owner->id);
        app(OrderStateMachine::class)->transition($order, 'confirmed', $owner->id);

        $response = $this->actingAs($owner)
            ->getJson("/api/v1/orders/{$order->public_id}")
            ->assertOk()
            ->assertJsonCount(2, 'data.status_history')
            ->assertJsonPath('data.status_history.0.from_status', null)
            ->assertJsonPath('data.status_history.0.to_status', 'pending_confirmation')
            ->assertJsonPath('data.status_history.1.to_status', 'confirmed');

        $this->assertArrayNotHasKey('actor_user_id', $response->json('data.status_history.0'));
        $this->assertNotNull($response->json('data.status_history.1.created_at'));
    }

    public function test_pre_phase05_order_has_empty_history_not_fabricated(): void
    {
        $owner = $this->makeUser();
        $order = $this->makeOrder(['user_id' => $owner->id, 'status' => 'confirmed']);

        $this->actingAs($owner)->getJson("/api/v1/orders/{$order->public_id}")
            ->assertOk()->assertJsonPath('data.status_history', []);
    }

    public function test_checkout_placement_records_initial_history(): void
    {
        $variant = $this->makeVariant($this->makeProduct(), ['stock_quantity' => 5]);
        [$cartId, $token] = $this->guestCartWith([$variant->id => 1]);
        $fingerprint = $this->quoteFingerprint($cartId, $token);

        $order = $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/checkout/confirm', $this->confirmPayload($cartId, $fingerprint))
            ->assertCreated()->json('data');

        $this->assertDatabaseHas('order_status_history', [
            'from_status' => null,
            'to_status' => 'pending_confirmation',
        ]);
        $this->assertSame(1, OrderStatusHistory::query()->count());

        $this->withHeader('X-Order-Phone', '01550000000')
            ->getJson("/api/v1/orders/{$order['public_id']}")
            ->assertOk()
            ->assertJsonCount(1, 'data.status_history')
            ->assertJsonPath('data.status_history.0.to_status', 'pending_confirmation');
    }
}
