<?php
namespace App\Http\Controllers\Admin;
use App\Http\Controllers\Controller; use App\Models\{Product,ProductVariant};
use App\Policies\SaveraAdminPolicy; use App\Services\AuditLogger;
use Illuminate\Http\Request; use Illuminate\Support\Facades\DB; use Illuminate\Support\Str;
use Illuminate\Validation\{Rule,ValidationException};
class ProductController extends Controller {
 public function index(Request $r){ $q=Product::query()->with('variants')->latest();
  if($s=$r->string('q')->trim()->value()) $q->where(fn($x)=>$x->where('name_ar','like',"%$s%")->orWhere('name_en','like',"%$s%"));
  return view('admin.products.index',['products'=>$q->paginate(20)]); }
 public function create(){ return view('admin.products.form',['product'=>new Product]); }
 public function store(Request $r){ return $this->save($r,new Product); }
 public function edit(Product $product){ $product->load('variants'); return view('admin.products.form',['product'=>$product]); }
 public function update(Request $r,Product $product){ return $this->save($r,$product); }
 public function destroy(Request $r,Product $product){
  abort_unless((new SaveraAdminPolicy)->delete($r->user()),403);
  $r->validate(['confirm_name'=>['required','string']],['confirm_name.required'=>'اكتب اسم المنتج للتأكيد.']);
  if(trim($r->input('confirm_name'))!==$product->name_ar&&trim($r->input('confirm_name'))!==($product->name_en??''))
   throw ValidationException::withMessages(['confirm_name'=>'الاسم المكتوب مش مطابق لاسم المنتج.']);
  $before=$product->toArray(); $product->delete();
  AuditLogger::log($r->user()->id,'product.deleted',$product,$before,null);
  return redirect()->route('admin.products.index')->with('toast',__('admin.deleted'));
 }
 private function save(Request $r,Product $product){
  $policy=new SaveraAdminPolicy; $canPrice=$policy->changePrices($r->user());
  $existingVariant=$product->exists?$product->variants()->first():null;
  $data=$r->validate([
   'name_ar'=>['required','string','max:190'],'name_en'=>['nullable','string','max:190'],
   'description_ar'=>['nullable','string'],'description_en'=>['nullable','string'],
   'status'=>['required','in:active,disabled,draft'],'image'=>['nullable','file','mimes:jpg,jpeg,png,webp','max:8192'],
   'variant_label_ar'=>['required','string','max:120'],'variant_label_en'=>['nullable','string','max:120'],
   'size_ml'=>['nullable','integer','min:1'],'sku'=>['required','string','max:64',Rule::unique('product_variants','sku')->ignore($existingVariant?->id)],
   'price'=>[$canPrice?'required':'sometimes','numeric','min:0'],
   'compare_at_price'=>['nullable','numeric','min:0'],
   'stock_quantity'=>['required','integer','min:0'],'low_stock_threshold'=>['nullable','integer','min:0'],
  ],['name_ar.required'=>'اكتب اسم المنتج بالعربي.','price.required'=>'اكتب السعر.',
     'price.numeric'=>'السعر لازم يكون رقم.','stock_quantity.integer'=>'المخزون لازم يكون عدد صحيح.']);
  if(!$canPrice&&($r->filled('price')||$r->filled('compare_at_price'))) abort(403,'تغيير الأسعار للإدارة بس.');
  if(!$canPrice&&$product->exists&&$product->status==='active'&&$data['status']!=='active')
   abort(403,'إخفاء منتج ظاهر للإدارة بس.'); // staff must not take a live product down
  $effectivePrice=$canPrice?(float)($data['price']??0):(float)($existingVariant?->price??0);
  if($data['status']==='active'&&$effectivePrice<=0&&($canPrice||$existingVariant)) // staff + brand-new: forced draft below instead
   throw ValidationException::withMessages(['price'=>'المنتج ما ينفعش يبقى ظاهر من غير سعر — الإدارة تحط السعر الأول.']);
  if(!empty($data['compare_at_price'])&&isset($data['price'])&&(float)$data['compare_at_price']<=(float)$data['price'])
   throw ValidationException::withMessages(['compare_at_price'=>'السعر قبل الخصم لازم يكون أعلى من السعر.']);
  return DB::transaction(function()use($r,$product,$data,$canPrice,$existingVariant){
   $before=$product->exists?array_merge($product->toArray(),['variant'=>$existingVariant?->toArray()]):null;
   $product->fill(['name_ar'=>$data['name_ar'],'name_en'=>$data['name_en']??null,
    'description_ar'=>$data['description_ar']??null,'description_en'=>$data['description_en']??null,
    'status'=>$data['status']]);
   if(!$canPrice&&!$product->variants()->exists()) $product->status='draft'; // staff-created: hidden until admin prices it
   if(!$product->exists) $product->slug=Str::slug($data['name_en']??$data['name_ar']).'-'.Str::random(4);
   if($r->hasFile('image')) $product->image_url='/storage/'.$r->file('image')->store('products','public');
   $product->save();
   $v=$product->variants()->first()??new ProductVariant(['product_id'=>$product->id]);
   $v->fill(['sku'=>$data['sku'],'label_ar'=>$data['variant_label_ar'],'label_en'=>$data['variant_label_en']??null,
    'size_ml'=>$data['size_ml']??null,'stock_quantity'=>$data['stock_quantity'],
    'low_stock_threshold'=>$data['low_stock_threshold']??null,'status'=>'active']);
   if($canPrice){ $v->price=$data['price']; $v->compare_at_price=$data['compare_at_price']??null; }
   elseif(!$v->exists){ $v->price='0.00'; $v->compare_at_price=null; } // price column is NOT NULL; 0.00 + draft, never visible
   $v->save();
   AuditLogger::log($r->user()->id,$before?'product.updated':'product.created',$product,$before,array_merge($product->fresh()->toArray(),['variant'=>$v->fresh()->toArray()]));
   return redirect()->route('admin.products.index')->with('toast',__('admin.saved'));
  });
 }
}
