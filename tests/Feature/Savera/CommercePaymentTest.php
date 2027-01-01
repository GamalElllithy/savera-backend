<?php

namespace Tests\Feature\Savera;

use App\Models\Order;
use App\Models\Payment;
use App\Services\SettingsRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\SaveraFixtures;
use Tests\TestCase;

/**
 * Commerce slice — payment abstraction. COD/manual placeholder drivers
 * only: no gateway, no keys, nothing paid without an admin action (or
 * the signed callback once a provider exists).
 *
 * Defined-not-run locally (no PHP in the authoring environment); run on
 * Jody/CI MySQL before any gate claim. Every amount/number below is a
 * TEST FIXTURE injected through settings/database — never a client
 * value, never a real account/wallet number.
 */
class CommercePaymentTest extends TestCase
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

    private function enableManual(): void
    {
        $settings = app(SettingsRepository::class);
        $settings->set('payment_manual_enabled', true);
        $settings->set('payment_manual_instructions_ar', 'تعليمات تحويل تجريبية للاختبار فقط');
    }

    public function test_options_are_honestly_unavailable_by_default(): void
    {
        $methods = $this->getJson('/api/v1/payments/options')->assertOk()
            ->json('data.methods');

        $this->assertSame(['cod', 'manual'], array_column($methods, 'method'));
        foreach ($methods as $method) {
            $this->assertFalse($method['available'], $method['method'].' must start disabled');
            $this->assertNotEmpty($method['reason_ar']);
            $this->assertNull($method['instructions_ar'], 'no invented instructions');
        }
    }

    public function test_manual_stays_unavailable_without_recorded_instructions(): void
    {
        app(SettingsRepository::class)->set('payment_manual_enabled', true);

        $methods = collect($this->getJson('/api/v1/payments/options')->assertOk()
            ->json('data.methods'))->keyBy('method');

        $this->assertFalse($methods['manual']['available']);
        $this->assertNull($methods['manual']['instructions_ar']);
    }

    public function test_enabled_methods_report_available_with_recorded_instructions(): void
    {
        $this->enableCod();
        $this->enableManual();

        $methods = collect($this->getJson('/api/v1/payments/options')->assertOk()
            ->json('data.methods'))->keyBy('method');

        $this->assertTrue($methods['cod']['available']);
        $this->assertTrue($methods['manual']['available']);
        $this->assertSame('تعليمات تحويل تجريبية للاختبار فقط', $methods['manual']['instructions_ar']);
    }

    public function test_intent_refused_while_method_unavailable_or_unknown(): void
    {
        $order = $this->makeOrder();

        $this->withHeader('X-Order-Phone', '01550000000')
            ->postJson("/api/v1/orders/{$order->public_id}/payments", ['method' => 'cod'])
            ->assertStatus(422)->assertJsonPath('error.code', 'PAYMENT_METHOD_UNAVAILABLE');

        $this->enableCod();
        $this->withHeader('X-Order-Phone', '01550000000')
            ->postJson("/api/v1/orders/{$order->public_id}/payments", ['method' => 'some-gateway'])
            ->assertStatus(422)->assertJsonPath('error.code', 'PAYMENT_METHOD_UNKNOWN');

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_intent_refused_while_total_not_final(): void
    {
        $this->enableCod();
        $order = $this->makeOrder([
            'shipping_amount' => null,
            'shipping_status' => 'pending_confirmation',
            'grand_total' => null,
        ]);

        $this->withHeader('X-Order-Phone', '01550000000')
            ->postJson("/api/v1/orders/{$order->public_id}/payments", ['method' => 'cod'])
            ->assertStatus(422)->assertJsonPath('error.code', 'PAYMENT_AMOUNT_NOT_FINAL');

        $this->assertDatabaseCount('payments', 0);
        $this->assertSame('unpaid', $order->fresh()->payment_status);
    }

    public function test_cod_intent_lifecycle_admin_marks_paid_with_history_and_audit(): void
    {
        $this->enableCod();
        $order = $this->makeOrder();
        $admin = $this->makeUser('admin');

        $payment = $this->withHeader('X-Order-Phone', '01550000000')
            ->postJson("/api/v1/orders/{$order->public_id}/payments", [
                'method' => 'cod',
                'idempotency_key' => (string) Str::uuid(),
            ])->assertCreated()->json('data');

        $this->assertSame('pending', $payment['status']);
        $this->assertSame('270.00', $payment['amount'], 'server grand_total, never client money');
        $fresh = $order->fresh();
        $this->assertSame('pending', $fresh->payment_status);
        $this->assertSame('cod', $fresh->payment_method);
        $this->assertDatabaseHas('payment_status_history', [
            'payment_id' => $payment['id'], 'from_status' => null,
            'to_status' => 'pending', 'source' => 'customer',
        ]);

        $this->actingAs($admin)
            ->postJson("/api/v1/admin/orders/{$order->public_id}/payments/{$payment['id']}/transition",
                ['to' => 'paid', 'note' => 'اتحصّل كاش'])
            ->assertOk()->assertJsonPath('data.status', 'paid');

        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertDatabaseHas('payment_status_history', [
            'payment_id' => $payment['id'], 'from_status' => 'pending',
            'to_status' => 'paid', 'source' => 'admin', 'actor_user_id' => $admin->id,
        ]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'payment.status_changed']);
    }

    public function test_intent_creation_is_idempotent_and_key_scoped_by_provider(): void
    {
        $this->enableCod();
        $this->enableManual();
        $order = $this->makeOrder();
        $key = (string) Str::uuid();

        $first = $this->withHeader('X-Order-Phone', '01550000000')
            ->postJson("/api/v1/orders/{$order->public_id}/payments",
                ['method' => 'cod', 'idempotency_key' => $key])
            ->assertCreated()->json('data.id');

        // Same key + same payload: original payment, no duplicate.
        $this->withHeader('X-Order-Phone', '01550000000')
            ->postJson("/api/v1/orders/{$order->public_id}/payments",
                ['method' => 'cod', 'idempotency_key' => $key])
            ->assertOk()->assertJsonPath('data.id', $first);

        // No key, same method: existing pending intent returned.
        $this->withHeader('X-Order-Phone', '01550000000')
            ->postJson("/api/v1/orders/{$order->public_id}/payments", ['method' => 'cod'])
            ->assertOk()->assertJsonPath('data.id', $first);

        // Same key, different provider (checkout-wiring slice,
        // migration 000013): keys are provider-scoped, so this is a
        // different key namespace — a separate manual intent, no
        // collision and no 409. Same-provider key reuse with a
        // different payload still conflicts (CheckoutWiringTest).
        $manualId = $this->withHeader('X-Order-Phone', '01550000000')
            ->postJson("/api/v1/orders/{$order->public_id}/payments",
                ['method' => 'manual', 'idempotency_key' => $key])
            ->assertCreated()->json('data.id');
        $this->assertNotSame($first, $manualId);

        $this->assertDatabaseCount('payments', 2);
    }

    public function test_client_money_fields_are_rejected(): void
    {
        $this->enableCod();
        $order = $this->makeOrder();

        $this->withHeader('X-Order-Phone', '01550000000')
            ->postJson("/api/v1/orders/{$order->public_id}/payments",
                ['method' => 'cod', 'amount' => '1.00'])
            ->assertStatus(422)->assertJsonPath('error.code', 'PRICE_MISMATCH');

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_stranger_cannot_create_or_list_payments(): void
    {
        $this->enableCod();
        $order = $this->makeOrder();

        $this->postJson("/api/v1/orders/{$order->public_id}/payments", ['method' => 'cod'])
            ->assertStatus(404);
        $this->withHeader('X-Order-Phone', '01000000000')
            ->getJson("/api/v1/orders/{$order->public_id}/payments")
            ->assertStatus(404);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_status_changes_are_admin_only(): void
    {
        $this->enableCod();
        $order = $this->makeOrder();
        $paymentId = $this->withHeader('X-Order-Phone', '01550000000')
            ->postJson("/api/v1/orders/{$order->public_id}/payments", ['method' => 'cod'])
            ->assertCreated()->json('data.id');
        $url = "/api/v1/admin/orders/{$order->public_id}/payments/{$paymentId}/transition";

        $this->postJson($url, ['to' => 'paid'])->assertStatus(401);
        $this->actingAs($this->makeUser('customer'))->postJson($url, ['to' => 'paid'])
            ->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');
        $this->actingAs($this->makeUser('staff'))->postJson($url, ['to' => 'paid'])
            ->assertStatus(403);

        $this->assertSame('pending', Payment::query()->find($paymentId)->status);
        $this->assertSame('pending', $order->fresh()->payment_status);
    }

    public function test_invalid_transitions_and_refund_flow(): void
    {
        $this->enableCod();
        $order = $this->makeOrder();
        $admin = $this->makeUser('admin');
        $paymentId = $this->withHeader('X-Order-Phone', '01550000000')
            ->postJson("/api/v1/orders/{$order->public_id}/payments", ['method' => 'cod'])
            ->assertCreated()->json('data.id');
        $url = "/api/v1/admin/orders/{$order->public_id}/payments/{$paymentId}/transition";

        // pending -> refunded is not a thing.
        $this->actingAs($admin)->postJson($url, ['to' => 'refunded'])
            ->assertStatus(422)->assertJsonPath('error.code', 'INVALID_PAYMENT_TRANSITION');

        $this->actingAs($admin)->postJson($url, ['to' => 'paid'])->assertOk();
        // paid -> failed is not a thing either.
        $this->actingAs($admin)->postJson($url, ['to' => 'failed'])
            ->assertStatus(422)->assertJsonPath('error.code', 'INVALID_PAYMENT_TRANSITION');

        $this->actingAs($admin)->postJson($url, ['to' => 'refunded'])->assertOk()
            ->assertJsonPath('data.status', 'refunded');
        $this->assertSame('refunded', $order->fresh()->payment_status);
    }

    public function test_failed_and_cancelled_attempts_sync_order_and_allow_new_intent(): void
    {
        $this->enableCod();
        $order = $this->makeOrder();
        $admin = $this->makeUser('admin');

        $firstId = $this->withHeader('X-Order-Phone', '01550000000')
            ->postJson("/api/v1/orders/{$order->public_id}/payments", ['method' => 'cod'])
            ->assertCreated()->json('data.id');
        $this->actingAs($admin)
            ->postJson("/api/v1/admin/orders/{$order->public_id}/payments/{$firstId}/transition",
                ['to' => 'failed'])->assertOk();
        $this->assertSame('failed', $order->fresh()->payment_status);

        // A fresh attempt is a new intent, not a resurrected row.
        $secondId = $this->withHeader('X-Order-Phone', '01550000000')
            ->postJson("/api/v1/orders/{$order->public_id}/payments", ['method' => 'cod'])
            ->assertCreated()->json('data.id');
        $this->assertNotSame($firstId, $secondId);

        $this->actingAs($admin)
            ->postJson("/api/v1/admin/orders/{$order->public_id}/payments/{$secondId}/transition",
                ['to' => 'cancelled'])->assertOk();
        $this->assertSame('unpaid', $order->fresh()->payment_status);
    }

    public function test_marking_paid_refused_when_total_moved_after_intent(): void
    {
        $this->enableCod();
        $order = $this->makeOrder();
        $admin = $this->makeUser('admin');
        $paymentId = $this->withHeader('X-Order-Phone', '01550000000')
            ->postJson("/api/v1/orders/{$order->public_id}/payments", ['method' => 'cod'])
            ->assertCreated()->json('data.id');

        // Shipping confirmed differently: total changes under the intent.
        $order->update(['grand_total' => '290.00', 'shipping_amount' => '70.00']);

        $this->actingAs($admin)
            ->postJson("/api/v1/admin/orders/{$order->public_id}/payments/{$paymentId}/transition",
                ['to' => 'paid'])
            ->assertStatus(409)->assertJsonPath('error.code', 'PAYMENT_AMOUNT_MISMATCH');
        $this->assertSame('pending', $order->fresh()->payment_status);
    }

    public function test_cancelled_or_paid_orders_refuse_new_intents(): void
    {
        $this->enableCod();
        $cancelled = $this->makeOrder(['status' => 'cancelled']);
        $this->withHeader('X-Order-Phone', '01550000000')
            ->postJson("/api/v1/orders/{$cancelled->public_id}/payments", ['method' => 'cod'])
            ->assertStatus(422)->assertJsonPath('error.code', 'ORDER_CANCELLED');

        $paid = $this->makeOrder(['payment_status' => 'paid']);
        $this->withHeader('X-Order-Phone', '01550000000')
            ->postJson("/api/v1/orders/{$paid->public_id}/payments", ['method' => 'cod'])
            ->assertStatus(409)->assertJsonPath('error.code', 'ALREADY_PAID');
    }

    public function test_callback_provider_allowlist_enforced_only_when_configured(): void
    {
        $order = $this->makeOrder();
        $body = json_encode([
            'provider_event_id' => 'evt-allowlist-1',
            'event_type' => 'payment_succeeded',
            'order_public_id' => $order->public_id,
            'amount' => '270.00',
            'currency' => 'EGP',
        ]);

        // Configured allowlist: unknown provider refused before signature.
        config(['savera.payment_callback_secret' => 'fixture-secret']);
        config(['savera.payment_callback_providers' => ['fixture-gateway']]);
        $this->call('POST', '/api/v1/payments/callback/unknown-provider', [], [], [],
            ['CONTENT_TYPE' => 'application/json',
             'HTTP_X_SAVERA_SIGNATURE' => hash_hmac('sha256', $body, 'fixture-secret')], $body)
            ->assertStatus(404)->assertJsonPath('error.code', 'PROVIDER_NOT_ALLOWED');
        $this->assertSame('unpaid', $order->fresh()->payment_status);
        $this->assertDatabaseHas('payment_events', [
            'provider' => 'unknown-provider', 'result' => 'provider_not_allowed',
            'signature_valid' => false,
        ]);

        // Allowlisted provider with a valid signature still works.
        $this->call('POST', '/api/v1/payments/callback/fixture-gateway', [], [], [],
            ['CONTENT_TYPE' => 'application/json',
             'HTTP_X_SAVERA_SIGNATURE' => hash_hmac('sha256', $body, 'fixture-secret')], $body)
            ->assertOk();
        $this->assertSame('paid', Order::query()->find($order->id)->payment_status);
    }
}
