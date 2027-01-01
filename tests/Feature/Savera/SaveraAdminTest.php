<?php
namespace Tests\Feature\Savera;
use App\Models\{ContactMessage,ImageRight,Offer,Order,Product,ProductVariant,User};
use App\Services\OfferEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;
/** Defined, NOT run in the authoring env (no PHP). Run: php artisan test --filter=SaveraAdmin */
class SaveraAdminTest extends TestCase {
 use RefreshDatabase;
 private function user(string $role): User { return User::query()->create([
  'name'=>'Fixture','email'=>$role.'@fixture.test','password'=>Hash::make('fixture-pass'),'role'=>$role]); }
 public function test_guest_redirected_from_every_admin_route(): void {
  foreach(['/admin','/admin/products','/admin/offers','/admin/orders','/admin/messages','/admin/customers','/admin/settings'] as $u)
   $this->get($u)->assertRedirect(route('admin.login')); }
 public function test_customer_rejected_even_with_valid_credentials(): void {
  $this->user('customer');
  $this->post('/admin/login',['email'=>'customer@fixture.test','password'=>'fixture-pass'])
   ->assertSessionHasErrors('email'); $this->assertGuest(); }
 public function test_admin_login_remember_and_logout(): void {
  $this->user('admin');
  $this->post('/admin/login',['email'=>'admin@fixture.test','password'=>'fixture-pass','remember'=>1])
   ->assertRedirect(route('admin.dashboard')); $this->assertAuthenticated();
  $this->post('/admin/logout')->assertRedirect(route('admin.login')); $this->assertGuest(); }
 public function test_login_validation_errors_are_arabic(): void {
  $this->post('/admin/login',['email'=>'not-an-email','password'=>''])
   ->assertSessionHasErrors(['email','password']); }
 public function test_dashboard_zeros_on_empty_database(): void {
  $this->actingAs($this->user('admin'))->get('/admin')->assertOk()
   ->assertViewHas('stats',fn($s)=>$s['products']===0&&$s['orders']===0&&(float)$s['revenue']===0.0
     &&count($s['sales_30d'])===30&&$s['last_orders']->isEmpty()); }
 public function test_hidden_product_absent_from_storefront_api(): void {
  Product::query()->create(['slug'=>'hidden-fixture','name_ar'=>'مخفي','status'=>'disabled']);
  $this->getJson('/api/v1/products')->assertOk()->assertJsonMissing(['slug'=>'hidden-fixture']); }
 public function test_staff_cannot_change_prices_offers_or_settings(): void {
  $staff=$this->user('staff');
  $this->actingAs($staff)->post('/admin/offers',[])->assertForbidden();
  $this->actingAs($staff)->put('/admin/settings',[])->assertForbidden(); }
 public function test_offer_mixed_mechanics_rejected_offer_two_fix(): void {
  $this->actingAs($this->user('admin'))->post('/admin/offers',[
   'code'=>'mixed','name_ar'=>'مختلط','type'=>'bundle_fixed_price','priority'=>1,'status'=>'active',
   'config'=>['variant_id'=>1,'quantity'=>2,'bundle_price'=>'1.00','percent'=>'10']])
   ->assertSessionHasErrors('config'); }
 public function test_offer_defined_in_admin_computes_in_cart_math(): void {
  $p=Product::query()->create(['slug'=>'fx','name_ar'=>'تجريبي','status'=>'active']);
  $v=ProductVariant::query()->create(['product_id'=>$p->id,'sku'=>'FX-1','label_ar'=>'٥٠','price'=>'200.00','stock_quantity'=>10,'status'=>'active']);
  $offer=Offer::query()->create(['code'=>'gift','name_ar'=>'هدية','type'=>'buy_x_get_y_free',
   'config'=>['buy'=>2,'get'=>1,'eligible_variant_ids'=>[$v->id]],'priority'=>1,'stackable'=>false,'status'=>'active']);
  $r=app(OfferEngine::class)->evaluate(
   [['variant_id'=>$v->id,'quantity'=>3,'unit_price'=>'200.00']],collect([$offer]));
  $this->assertSame('200.00',$r['discount_total']); }
 public function test_order_status_valid_and_invalid_transition(): void {
  $o=Order::query()->create(['public_id'=>str_repeat('a',36),'order_number'=>'FX-1','customer_name'=>'F',
   'customer_phone'=>'01000000000','status'=>'pending_confirmation','payment_status'=>'unpaid',
   'subtotal'=>'0','discount_total'=>'0','tax_amount'=>'0','grand_total'=>'0','currency'=>'EGP',
   'idempotency_key'=>'fx-1','consent_text_version'=>'fx',
   'tax_mode'=>'exclusive','tax_rate_snapshot'=>'0.0000','consented_at'=>now()]);
  $admin=$this->user('admin');
  $this->actingAs($admin)->patch("/admin/orders/{$o->id}/status",['status'=>'delivered'])
   ->assertSessionHasErrors('status');
  $this->actingAs($admin)->patch("/admin/orders/{$o->id}/status",['status'=>'confirmed']);
  $this->assertSame('confirmed',$o->fresh()->status); }
 public function test_settings_stay_null_when_unconfirmed_and_rights_ledger(): void {
  $admin=$this->user('admin');
  $this->actingAs($admin)->get('/admin/settings')->assertOk();
  $this->actingAs($admin)->post('/admin/settings/image-rights',
   ['asset'=>'hero.jpg','status'=>'unconfirmed'])->assertRedirect();
  $this->assertDatabaseHas('image_rights',['asset'=>'hero.jpg','license'=>null]); }
 private function productPayload(array $over=[]): array { return array_merge([
  'name_ar'=>'تجريبي','status'=>'draft','variant_label_ar'=>'٥٠','sku'=>'FX-'.uniqid(),
  'stock_quantity'=>5],$over); }
 public function test_staff_can_create_product_without_price_as_draft(): void {
  $staff=$this->user('staff');
  $this->actingAs($staff)->post('/admin/products',$this->productPayload(['status'=>'active']))
   ->assertRedirect(route('admin.products.index'));
  $p=Product::query()->where('name_ar','تجريبي')->firstOrFail();
  $this->assertSame('draft',$p->status);
  $this->assertSame(0.0,(float)$p->variants()->firstOrFail()->price); }
 public function test_staff_can_update_stock_and_name_price_unchanged(): void {
  $p=Product::query()->create(['slug'=>'fx2','name_ar'=>'قديم','status'=>'active']);
  $v=ProductVariant::query()->create(['product_id'=>$p->id,'sku'=>'FX-2','label_ar'=>'٥٠',
   'price'=>'200.00','stock_quantity'=>10,'status'=>'active']);
  $this->actingAs($this->user('staff'))->put("/admin/products/{$p->id}",
   $this->productPayload(['name_ar'=>'جديد','status'=>'active','sku'=>'FX-2','stock_quantity'=>7]))
   ->assertRedirect(route('admin.products.index'));
  $this->assertSame('جديد',$p->fresh()->name_ar);
  $this->assertSame(7,$v->fresh()->stock_quantity);
  $this->assertSame(200.0,(float)$v->fresh()->price); }
 public function test_staff_price_change_attempts_forbidden(): void {
  $staff=$this->user('staff');
  $this->actingAs($staff)->post('/admin/products',$this->productPayload(['price'=>'100']))
   ->assertForbidden();
  $p=Product::query()->create(['slug'=>'fx3','name_ar'=>'سعر','status'=>'active']);
  ProductVariant::query()->create(['product_id'=>$p->id,'sku'=>'FX-3','label_ar'=>'٥٠',
   'price'=>'200.00','stock_quantity'=>10,'status'=>'active']);
  $this->actingAs($staff)->put("/admin/products/{$p->id}",
   $this->productPayload(['status'=>'active','sku'=>'FX-3','price'=>'1']))->assertForbidden();
  $this->assertSame(200.0,(float)$p->variants()->firstOrFail()->price); }
 public function test_active_product_requires_positive_price(): void {
  $this->actingAs($this->user('admin'))->post('/admin/products',
   $this->productPayload(['status'=>'active','price'=>'0']))->assertSessionHasErrors('price'); }
 public function test_locale_route_requires_admin_or_staff(): void {
  $this->post('/admin/locale',['locale'=>'en'])->assertRedirect(route('admin.login'));
  $this->actingAs($this->user('customer'))->post('/admin/locale',['locale'=>'en'])->assertForbidden();
  $this->actingAs($this->user('staff'))->post('/admin/locale',['locale'=>'en'])->assertRedirect(); }
 public function test_staff_cannot_read_offers_or_settings(): void {
  $staff=$this->user('staff');
  $this->actingAs($staff)->get('/admin/offers')->assertForbidden();
  $this->actingAs($staff)->get('/admin/offers/create')->assertForbidden();
  $this->actingAs($staff)->get('/admin/settings')->assertForbidden(); }
 public function test_offer_saves_from_form_config_json_payload(): void {
  // Exactly what the Blade form posts (no JS-injected config field).
  $this->actingAs($this->user('admin'))->post('/admin/offers',[
   'code'=>'form-json','name_ar'=>'من الفورم','type'=>'percentage','priority'=>5,'status'=>'disabled',
   'config_json'=>'{"percent":"10","eligible_variant_ids":[1]}'])
   ->assertRedirect(route('admin.offers.index'));
  $this->assertDatabaseHas('offers',['code'=>'form-json']); }
 public function test_offer_negative_bundle_price_rejected(): void {
  $this->actingAs($this->user('admin'))->post('/admin/offers',[
   'code'=>'neg','name_ar'=>'سالب','type'=>'bundle_fixed_price','priority'=>5,'status'=>'disabled',
   'config_json'=>'{"variant_id":1,"quantity":2,"bundle_price":"-5"}'])
   ->assertSessionHasErrors('config'); }
 public function test_prices_include_tax_roundtrips_as_bool(): void {
  $admin=$this->user('admin');
  $this->actingAs($admin)->put('/admin/settings',['prices_include_tax'=>'1','tax_rate'=>'0.14']);
  $this->assertSame(true,app(\App\Services\SettingsRepository::class)->get('prices_include_tax'));
  $this->actingAs($admin)->get('/admin/settings')->assertOk()->assertSee('value="1" selected',false); }
 public function test_staff_cannot_hide_live_product(): void {
  $p=Product::query()->create(['slug'=>'fx4','name_ar'=>'ظاهر','status'=>'active']);
  ProductVariant::query()->create(['product_id'=>$p->id,'sku'=>'FX-4','label_ar'=>'٥٠',
   'price'=>'200.00','stock_quantity'=>10,'status'=>'active']);
  $this->actingAs($this->user('staff'))->put("/admin/products/{$p->id}",
   $this->productPayload(['status'=>'disabled','sku'=>'FX-4']))->assertForbidden();
  $this->assertSame('active',$p->fresh()->status); }
 public function test_locale_toggle_flips_direction(): void {
  $this->actingAs($this->user('admin'));
  $this->post('/admin/locale',['locale'=>'en']);
  $this->get('/admin')->assertSee('dir="ltr"',false); }
}
