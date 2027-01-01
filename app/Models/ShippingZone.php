<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ShippingZone extends Model
{
    protected $fillable = ['name_ar', 'name_en', 'governorates', 'status'];

    protected $casts = ['governorates' => 'array'];

    public function rates(): HasMany
    {
        return $this->hasMany(ShippingRate::class, 'zone_id');
    }

    /** Fallback: requested locale -> ar -> en -> null (empty = missing). */
    public function localized(string $field, string $locale): ?string
    {
        foreach (array_unique([$locale, 'ar', 'en']) as $candidate) {
            $value = $this->{"{$field}_{$candidate}"} ?? null;
            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return null;
    }
}
