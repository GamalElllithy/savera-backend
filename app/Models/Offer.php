<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class Offer extends Model
{
    protected $fillable = ['code','name_ar','name_en','type','config','priority','stackable','starts_at','ends_at','status'];
    protected $casts = ['config'=>'array','stackable'=>'boolean','priority'=>'integer','starts_at'=>'datetime','ends_at'=>'datetime'];
    public function isCurrentlyActive(): bool
    {
        $now = now();
        return $this->status === 'active'
            && ($this->starts_at === null || $this->starts_at->lte($now))
            && ($this->ends_at === null || $this->ends_at->gt($now));
    }
    /** Variant ids this offer can consume, from its admin config. */
    public function eligibleVariantIds(): array
    {
        $c = $this->config ?? [];
        if (isset($c['variant_id'])) return [(int) $c['variant_id']];
        return array_map('intval', $c['eligible_variant_ids'] ?? []);
    }
}
