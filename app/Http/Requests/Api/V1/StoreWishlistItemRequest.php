<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class StoreWishlistItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'product_id' => ['required', 'integer', 'exists:products,id'],
            // Optional size choice; must belong to the product (checked in
            // the controller, where both models are loaded together).
            'variant_id' => ['sometimes', 'nullable', 'integer', 'exists:product_variants,id'],
        ];
    }
}
