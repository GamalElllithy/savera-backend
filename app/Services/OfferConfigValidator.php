<?php
namespace App\Services;
use Illuminate\Validation\ValidationException;
/**
 * Offer Two fix: exactly ONE mechanic per offer, defined in admin, computed
 * by OfferEngine in the cart. Mixed-mechanic config (the old Offer Two:
 * displayed in store, absent from cart math) is rejected at save time.
 * percent=percentage, bundle=bundle_fixed_price, gift=buy_x_get_y_free.
 */
class OfferConfigValidator {
 public const TYPES=['percentage','bundle_fixed_price','buy_x_get_y_free','second_half_price','fixed_amount'];
 private const KEYS=[
  'percentage'=>['percent','eligible_variant_ids'],
  'fixed_amount'=>['amount','eligible_variant_ids'],
  'bundle_fixed_price'=>['variant_id','quantity','bundle_price'],
  'buy_x_get_y_free'=>['buy','get','eligible_variant_ids'],
  'second_half_price'=>['eligible_variant_ids'],
 ];
 public static function validate(string $type,array $config): array {
  if(!isset(self::KEYS[$type])) throw ValidationException::withMessages(['type'=>'نوع العرض مش معروف.']);
  $extra=array_diff(array_keys($config),self::KEYS[$type]);
  if($extra) throw ValidationException::withMessages(['config'=>'العرض لازم يكون بآلية واحدة بس. شيل: '.implode(', ',$extra)]);
  $need=match($type){'percentage'=>['percent'],'fixed_amount'=>['amount'],
   'bundle_fixed_price'=>['variant_id','quantity','bundle_price'],
   'buy_x_get_y_free'=>['buy','get'],default=>[]};
  foreach($need as $k) if(!isset($config[$k])||$config[$k]==='')
   throw ValidationException::withMessages(['config'=>"ناقص في تعريف العرض: {$k}"]);
  if($type==='percentage'&&((float)$config['percent']<=0||(float)$config['percent']>100))
   throw ValidationException::withMessages(['config'=>'النسبة لازم تكون بين صفر و١٠٠.']);
  return $config;
 }
}
