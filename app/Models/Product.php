<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'slug', 'name_ar', 'name_en', 'description_ar', 'description_en',
        'status', 'seo_title', 'seo_description', 'image_url', 'og_image_url', 'sort_order',
    ];

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    public function activeVariants(): HasMany
    {
        return $this->variants()->where('status', 'active');
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}
