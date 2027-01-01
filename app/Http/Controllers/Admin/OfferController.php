<?php
namespace App\Http\Controllers\Admin;
use App\Http\Controllers\Controller; use App\Models\{Offer,ProductVariant};
use App\Services\{AuditLogger,OfferConfigValidator,OfferEngine};
use Illuminate\Http\Request; use Illuminate\Validation\{Rule,ValidationException};
class OfferController extends Controller {
 private function guard(Request $r){ abort_unless($r->user()->isAdmin(),403,'العروض للإدارة بس.'); }
 public function index(Request $r){ $this->guard($r); return view('admin.offers.index',['offers'=>Offer::query()->latest()->paginate(20)]); }
 public function create(Request $r){ $this->guard($r); return view('admin.offers.form',['offer'=>new Offer,'variants'=>ProductVariant::query()->with('product')->get()]); }
 public function store(Request $r){ return $this->save($r,new Offer); }
 public function edit(Request $r,Offer $offer){ $this->guard($r); return view('admin.offers.form',['offer'=>$offer,'variants'=>ProductVariant::query()->with('product')->get()]); }
 public function update(Request $r,Offer $offer){ return $this->save($r,$offer); }
 public function destroy(Request $r,Offer $offer){ $this->guard($r); $before=$offer->toArray(); $offer->delete(); AuditLogger::log($r->user()->id,'offer.deleted',$offer,$before,null);
  return redirect()->route('admin.offers.index')->with('toast',__('admin.deleted')); }
 /** Live preview: run the would-be offer through the real cart engine. */
 public function preview(Request $r,OfferEngine $engine){
  $this->guard($r);
  $data=$r->validate(['type'=>['required','string'],'config'=>['sometimes','array'],'config_json'=>['sometimes','nullable','string'],
   'variant_id'=>['required','integer'],'quantity'=>['required','integer','min:1']]);
  $cfg=$data['config']??json_decode($data['config_json']??'{}',true);
  $config=OfferConfigValidator::validate($data['type'],is_array($cfg)?$cfg:[]);
  $variant=ProductVariant::query()->findOrFail($data['variant_id']);
  $offer=new Offer(['code'=>'preview','name_ar'=>'معاينة','type'=>$data['type'],'config'=>$config,'priority'=>1,'stackable'=>false,'status'=>'active']);
  $result=$engine->evaluate([['variant_id'=>$variant->id,'quantity'=>$data['quantity'],'unit_price'=>(string)$variant->price]],collect([$offer]));
  return response()->json(['discount_total'=>$result['discount_total']]);
 }
 private function save(Request $r,Offer $offer){
  $this->guard($r);
  $data=$r->validate(['code'=>['required','string','max:64',Rule::unique('offers','code')->ignore($offer->id)],'name_ar'=>['required','string','max:190'],
   'name_en'=>['nullable','string','max:190'],'type'=>['required','string'],'config'=>['sometimes','array'],'config_json'=>['sometimes','nullable','string'],
   'priority'=>['required','integer'],'stackable'=>['sometimes','boolean'],
   'starts_at'=>['nullable','date'],'ends_at'=>['nullable','date','after_or_equal:starts_at'],
   'status'=>['required','in:active,disabled']],
   ['code.required'=>'اكتب كود العرض.','name_ar.required'=>'اكتب اسم العرض.']);
  $cfg=$data['config']??json_decode($data['config_json']??'{}',true); unset($data['config_json']);
  $data['config']=OfferConfigValidator::validate($data['type'],is_array($cfg)?$cfg:[]);
  $data['stackable']=(bool)($data['stackable']??false);
  $before=$offer->exists?$offer->toArray():null; $offer->fill($data);
  if($offer->status==='active'){ try{
   OfferEngine::assertNoPriorityConflict($offer,Offer::query()->where('status','active')->get());
  }catch(\Throwable $e){ throw ValidationException::withMessages(['priority'=>$e->getMessage()]); } }
  $offer->save();
  AuditLogger::log($r->user()->id,$before?'offer.updated':'offer.created',$offer,$before,$offer->fresh()->toArray());
  return redirect()->route('admin.offers.index')->with('toast',__('admin.saved'));
 }
}
