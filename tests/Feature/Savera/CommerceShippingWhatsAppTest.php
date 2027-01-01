<?php

namespace Tests\Feature\Savera;

use App\Http\Requests\Api\V1\ShippingRateRequest;
use App\Http\Requests\Api\V1\ShippingZoneRequest;
use App\Models\ShippingRate;
use App\Models\ShippingZone;
use App\Services\SettingsRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Tests\Support\SaveraFixtures;
use Tests\TestCase;

/**
 * Commerce slice — shipping zones/rates display, pickup option, and the
 * WhatsApp order path. Null-config honesty throughout: no invented
 * fees, pickup points, or WhatsApp numbers.
 *
 * Defined-not-run locally (no PHP in the authoring environment). Every
 * rate/number/address below is a TEST FIXTURE recorded explicitly —
 * never a client value.
 */
class CommerceShippingWhatsAppTest extends TestCase
{
    use RefreshDatabase;
    use SaveraFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSavera();
    }

    private function fixtureZoneRate(array $zoneOverrides = [], array $rateOverrides = []): ShippingZone
    {
        $zone = ShippingZone::query()->create(array_merge([
            'name_ar' => 'القاهرة الكبرى',
            'name_en' => 'Greater Cairo',
            'governorates' => ['القاهرة'],
            'status' => 'active',
        ], $zoneOverrides));
        ShippingRate::query()->create(array_merge([
            'zone_id' => $zone->id, 'amount' => '50.00',
        ], $rateOverrides));

        return $zone;
    }

    public function test_shipping_options_unknown_without_recorded_rates(): void
    {
        $data = $this->getJson('/api/v1/shipping/options?governorate='.urlencode('القاهرة'))
            ->assertOk()->json('data');

        $this->assertFalse($data['delivery']['available']);
        $this->assertNull($data['delivery']['amount'], 'never 0 as unknown');
        $this->assertSame('يتحدد بعد التأكيد', $data['delivery']['text']);
        $this->assertFalse($data['pickup']['available']);
        $this->assertNull($data['pickup']['amount']);
        $this->assertNull($data['pickup']['address_ar']);
    }

    public function test_shipping_options_use_recorded_zone_rate(): void
    {
        $this->fixtureZoneRate([], ['free_over_amount' => '500.00']);

        $data = $this->getJson('/api/v1/shipping/options?governorate='.urlencode('القاهرة'))
            ->assertOk()->json('data');

        $this->assertTrue($data['delivery']['available']);
        $this->assertSame('50.00', $data['delivery']['amount']);
        $this->assertSame('quoted', $data['delivery']['status']);
        $this->assertSame('500.00', $data['delivery']['free_over_amount']);
        $this->assertNull($data['delivery']['free_applied'],
            'eligibility unknown without a server net total');

        // Unrecorded governorate stays honestly unknown.
        $other = $this->getJson('/api/v1/shipping/options?governorate='.urlencode('أسوان'))
            ->assertOk()->json('data');
        $this->assertFalse($other['delivery']['available']);
        $this->assertNull($other['delivery']['amount']);
    }

    public function test_disabled_zone_and_expired_rate_never_quoted(): void
    {
        $this->fixtureZoneRate(['status' => 'disabled']);
        $data = $this->getJson('/api/v1/shipping/options?governorate='.urlencode('القاهرة'))
            ->assertOk()->json('data');
        $this->assertFalse($data['delivery']['available']);

        ShippingZone::query()->update(['status' => 'active']);
        ShippingRate::query()->update(['ends_at' => now()->subDay()]);
        $data = $this->getJson('/api/v1/shipping/options?governorate='.urlencode('القاهرة'))
            ->assertOk()->json('data');
        $this->assertFalse($data['delivery']['available']);
        $this->assertNull($data['delivery']['amount']);
    }

    public function test_zones_endpoint_lists_active_zones_only(): void
    {
        $this->fixtureZoneRate();
        $this->fixtureZoneRate(['name_ar' => 'منطقة مسودة', 'status' => 'draft',
            'governorates' => ['الجيزة']]);

        $data = $this->getJson('/api/v1/shipping/zones')->assertOk()->json('data');

        $this->assertCount(1, $data['zones']);
        $this->assertSame('50.00', $data['zones'][0]['amount']);
        $this->assertFalse($data['pickup']['available']);
    }

    public function test_pickup_requires_enable_flag_and_recorded_place(): void
    {
        $settings = app(SettingsRepository::class);

        // Enabled but no place recorded: still unavailable, no invention.
        $settings->set('pickup_enabled', true);
        $data = $this->getJson('/api/v1/shipping/options')->assertOk()->json('data');
        $this->assertFalse($data['pickup']['available']);
        $this->assertNull($data['pickup']['label_ar']);

        // Place recorded but amount not: available, amount honestly null.
        $settings->set('pickup_label_ar', 'نقطة استلام تجريبية');
        $settings->set('pickup_address_ar', 'عنوان تجريبي للاختبار');
        $data = $this->getJson('/api/v1/shipping/options')->assertOk()->json('data');
        $this->assertTrue($data['pickup']['available']);
        $this->assertNull($data['pickup']['amount'], 'pickup is not assumed free');
        $this->assertSame('يتحدد بعد التأكيد', $data['pickup']['text']);

        // Explicit recorded zero is a real policy: free_confirmed.
        $settings->set('pickup_amount', '0.00');
        $data = $this->getJson('/api/v1/shipping/options')->assertOk()->json('data');
        $this->assertSame('0.00', $data['pickup']['amount']);
        $this->assertSame('free_confirmed', $data['pickup']['status']);
    }

    public function test_shipping_admin_requests_are_admin_only_and_validated(): void
    {
        $zoneRequest = new ShippingZoneRequest();
        $zoneRequest->setUserResolver(fn () => $this->makeUser('customer'));
        $this->assertFalse($zoneRequest->authorize());
        $zoneRequest->setUserResolver(fn () => $this->makeUser('admin'));
        $this->assertTrue($zoneRequest->authorize());

        $rateRequest = new ShippingRateRequest();
        $validator = Validator::make(
            ['zone_id' => 999999, 'amount' => '-5'],
            $rateRequest->rules()
        );
        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('amount', $validator->errors()->toArray());
    }

    public function test_whatsapp_disabled_without_confirmed_number(): void
    {
        $variant = $this->makeVariant($this->makeProduct());
        $order = $this->makeOrder([], $variant);

        $data = $this->withHeader('X-Order-Phone', '01550000000')
            ->getJson("/api/v1/orders/{$order->public_id}/whatsapp")
            ->assertOk()->json('data');

        $this->assertFalse($data['available']);
        $this->assertSame('whatsapp_not_configured', $data['reason']);
        $this->assertNull($data['url'], 'never a fake/placeholder number link');
        $this->assertStringContainsString($order->order_number, $data['message']);
    }

    public function test_whatsapp_link_built_only_from_recorded_number(): void
    {
        // Fixture number recorded through settings, as operations would.
        app(SettingsRepository::class)->set('brand_whatsapp_number', '0100 000 0000');
        $variant = $this->makeVariant($this->makeProduct());
        $order = $this->makeOrder([], $variant);

        $data = $this->withHeader('X-Order-Phone', '01550000000')
            ->getJson("/api/v1/orders/{$order->public_id}/whatsapp")
            ->assertOk()->json('data');

        $this->assertTrue($data['available']);
        $this->assertStringStartsWith('https://wa.me/201000000000?text=', $data['url']);
        $decoded = urldecode(parse_url($data['url'], PHP_URL_QUERY));
        $this->assertStringContainsString($order->order_number, $decoded);
        $this->assertStringContainsString('270.00', $decoded);
        // Customer phone/email/full address stay out of the message.
        $this->assertStringNotContainsString('01550000000', $data['message']);
    }

    public function test_whatsapp_invalid_recorded_number_is_refused(): void
    {
        app(SettingsRepository::class)->set('brand_whatsapp_number', '123');
        $order = $this->makeOrder();

        $data = $this->withHeader('X-Order-Phone', '01550000000')
            ->getJson("/api/v1/orders/{$order->public_id}/whatsapp")
            ->assertOk()->json('data');

        $this->assertFalse($data['available']);
        $this->assertSame('whatsapp_invalid_configuration', $data['reason']);
        $this->assertNull($data['url']);
    }

    public function test_whatsapp_message_keeps_unknown_shipping_not_final(): void
    {
        $variant = $this->makeVariant($this->makeProduct());
        $order = $this->makeOrder([
            'shipping_amount' => null,
            'shipping_status' => 'pending_confirmation',
            'grand_total' => null,
        ], $variant);

        $data = $this->withHeader('X-Order-Phone', '01550000000')
            ->getJson("/api/v1/orders/{$order->public_id}/whatsapp")
            ->assertOk()->json('data');

        $this->assertStringContainsString('الشحن: يتحدد بعد التأكيد', $data['message']);
        $this->assertStringContainsString('المبلغ ليس نهائيًا', $data['message']);
        $this->assertStringNotContainsString('الإجمالي النهائي', $data['message']);
    }

    public function test_whatsapp_stranger_gets_404(): void
    {
        $order = $this->makeOrder();

        $this->getJson("/api/v1/orders/{$order->public_id}/whatsapp")->assertStatus(404);
        $this->withHeader('X-Order-Phone', '01000000000')
            ->getJson("/api/v1/orders/{$order->public_id}/whatsapp")
            ->assertStatus(404);
    }

    public function test_checkout_config_reports_honest_availability_flags(): void
    {
        $data = $this->getJson('/api/v1/checkout/config')->assertOk()->json('data');
        $this->assertFalse($data['whatsapp_available']);
        $this->assertFalse($data['pickup_available']);
        $this->assertArrayNotHasKey('brand_whatsapp_number', $data);
    }
}
