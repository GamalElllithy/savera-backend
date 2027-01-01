<?php
namespace App\Http\Controllers\Admin;
use App\Http\Controllers\Controller; use App\Models\{ImageRight,ShippingRate,ShippingZone};
use App\Services\{AuditLogger,SettingsRepository}; use Illuminate\Http\Request;
/** Missing client inputs stay null — saving an empty field keeps it missing. */
class SettingController extends Controller {
 private function guard(Request $r){ abort_unless($r->user()->isAdmin(),403,'الإعدادات للإدارة بس.'); }
 public function index(Request $r,SettingsRepository $s){ $this->guard($r);
  return view('admin.settings',['settings'=>collect(SettingsRepository::MISSING_CLIENT_INPUT_KEYS)
    ->mapWithKeys(fn($k)=>[$k=>$s->get($k)]),
   'zones'=>ShippingZone::query()->with('rates')->get(),'rights'=>ImageRight::query()->latest()->get()]);
 }
 public function update(Request $r,SettingsRepository $s){
  $this->guard($r);
  $data=$r->validate(['brand_whatsapp_number'=>['nullable','string','max:30'],
   'tax_rate'=>['nullable','numeric','min:0','max:1'],'prices_include_tax'=>['nullable','boolean'],
   'offers_valid_until_note'=>['nullable','string','max:255'],
   'zone_name'=>['nullable','string','max:120'],'zone_rate'=>['nullable','numeric','min:0'],
   'zone_governorates'=>['nullable','string','max:1000'],'zone_status'=>['nullable','in:active,disabled']]);
  foreach(['brand_whatsapp_number','tax_rate','prices_include_tax','offers_valid_until_note'] as $k)
   if(array_key_exists($k,$data)){ $v=$data[$k]===''?null:$data[$k];
    if($k==='prices_include_tax'&&$v!==null) $v=(bool)(int)$v; // store real bool, not "1"/"0" (view compares ===true)
    $s->set($k,$v,$r->user()->id); }
  if(!empty($data['zone_name'])&&isset($data['zone_rate'])&&$data['zone_rate']!==''){
   $govs=array_values(array_filter(array_map('trim',explode(',',(string)($data['zone_governorates']??'')))));
   $zone=ShippingZone::query()->updateOrCreate(['name_ar'=>$data['zone_name']],
    ['governorates'=>$govs?:null,'status'=>$data['zone_status']??($govs?'active':'disabled')]);
   ShippingRate::query()->updateOrCreate(['zone_id'=>$zone->id],['amount'=>$data['zone_rate']]);
  }
  AuditLogger::log($r->user()->id,'settings.updated',null,null,$data);
  return back()->with('toast',__('admin.saved'));
 }
 public function storeImageRight(Request $r){ $this->guard($r);
  $data=$r->validate(['asset'=>['required','string','max:255'],'source'=>['nullable','string','max:255'],
   'license'=>['nullable','string','max:190'],'commercial_use'=>['nullable','boolean'],
   'attribution'=>['nullable','string','max:255'],'status'=>['required','in:unconfirmed,licensed,replace'],
   'note'=>['nullable','string']],['asset.required'=>'اكتب اسم الصورة أو مسارها.']);
  ImageRight::query()->create($data); return back()->with('toast',__('admin.saved')); }
 public function destroyImageRight(Request $r,ImageRight $right){ $this->guard($r); $right->delete(); return back(); }
}
