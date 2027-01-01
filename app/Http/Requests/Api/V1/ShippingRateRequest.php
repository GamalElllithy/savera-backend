<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Admin-ready shipping rate validation (commerce slice). Amounts are
 * operations-recorded money: admin-only, non-negative, decimal — the
 * API never accepts a rate from a customer. ends_at must follow
 * starts_at when both are recorded.
 */
class ShippingRateRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && method_exists($user, 'isAdmin') && $user->isAdmin();
    }

    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'zone_id' => [$required, 'integer', 'exists:shipping_zones,id'],
            'amount' => [$required, 'numeric', 'min:0', 'max:999999.99'],
            'free_over_amount' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999.99'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date', 'after:starts_at'],
        ];
    }
}
