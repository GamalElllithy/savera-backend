<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Owner-scoped saved address (PHASE 05/07). See CustomerAddressPolicy. */
class CustomerAddress extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'user_id', 'label', 'recipient_name', 'phone', 'governorate',
        'city', 'address_text', 'landmark', 'is_default',
    ];

    protected $casts = ['is_default' => 'boolean'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
