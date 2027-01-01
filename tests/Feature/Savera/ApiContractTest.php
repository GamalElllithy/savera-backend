<?php

namespace Tests\Feature\Savera;

use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\SaveraFixtures;
use Tests\TestCase;

/** AC-API-01..04 (spec §6.4). */
class ApiContractTest extends TestCase
{
    use RefreshDatabase;
    use SaveraFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSavera();
    }

    public function test_AC_API_01_empty_list_returns_200_empty_array(): void
    {
        // PHASE 05 responses echo the resolved locale alongside data
        // (docs/phase05-api.md); pin ?locale=ar because the test
        // client sends Accept-Language: en by default, which the
        // resolver correctly honours ahead of the ar default.
        $this->getJson('/api/v1/products?locale=ar')
            ->assertOk()
            ->assertExactJson(['data' => [], 'locale' => 'ar']);
    }

    public function test_AC_API_02_rate_limit_429_retry_after_no_state_change(): void
    {
        // Login is throttled at 10/minute (routes/savera-api.php).
        $last = null;
        for ($i = 0; $i < 11; $i++) {
            $last = $this->postJson('/api/v1/auth/login', [
                'email' => 'nobody@example.test',
                'password' => 'wrong-password',
            ]);
        }
        $last->assertStatus(429);
        $this->assertNotNull($last->headers->get('Retry-After'));
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('stock_reservations', 0);
        $this->assertDatabaseCount('coupon_redemptions', 0);
    }

    public function test_AC_API_03_empty_cart_confirm_rejected(): void
    {
        [$cartId, $token] = $this->guestCartWith([]);
        $payload = $this->confirmPayload($cartId, 'any-fingerprint');

        foreach ([1, 2] as $attempt) { // same key, same rejection, no order
            $this->withHeader('X-Cart-Token', $token)
                ->postJson('/api/v1/checkout/confirm', $payload)
                ->assertStatus(422)
                ->assertJsonPath('error.code', 'EMPTY_CART');
        }
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('stock_reservations', 0);
    }

    public function test_AC_API_04_confirm_retry_after_timeout_same_order(): void
    {
        $variant = $this->makeVariant($this->makeProduct(), ['stock_quantity' => 5]);
        [$cartId, $token] = $this->guestCartWith([$variant->id => 2]);
        $fingerprint = $this->quoteFingerprint($cartId, $token);
        $payload = $this->confirmPayload($cartId, $fingerprint, [
            'idempotency_key' => (string) Str::uuid(),
        ]);

        $first = $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/checkout/confirm', $payload)->assertCreated()->json('data');
        // Simulated timeout retry: identical request, identical key.
        $retry = $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/checkout/confirm', $payload)->assertCreated()->json('data');

        $this->assertSame($first['order_number'], $retry['order_number']);
        $this->assertSame(1, Order::query()->count(), 'no second order');
        $this->assertSame(3, $variant->fresh()->stock_quantity, 'stock deducted once');
    }
}
