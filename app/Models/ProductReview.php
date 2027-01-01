<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A customer product review (commerce slice). Born 'pending'; only an
 * admin moderation moves it to approved/rejected, and the public API
 * returns approved reviews only. verified_purchase is set exclusively by
 * ReviewService when order evidence checks out (owner/phone match + the
 * order contains the product + the order passed confirmation) — it is
 * never taken from client input. author_email and moderation_note are
 * admin-side facts, hidden from serialization.
 */
class ProductReview extends Model
{
    public const STATUSES = ['pending', 'approved', 'rejected'];

    protected $fillable = [
        'product_id', 'user_id', 'order_id', 'author_name', 'author_email',
        'rating', 'locale', 'title_ar', 'title_en', 'body_ar', 'body_en',
        'status', 'verified_purchase', 'moderated_by', 'moderated_at',
        'moderation_note',
    ];

    protected $casts = [
        'rating' => 'integer',
        'verified_purchase' => 'boolean',
        'moderated_at' => 'datetime',
    ];

    protected $hidden = ['author_email', 'moderation_note', 'moderated_by', 'order_id', 'user_id'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function scopeApproved($query)
    {
        return $query->where('status', 'approved');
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
