<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Admin-ready collection validation (PHASE 05). No public write route is
 * registered in this slice — collection writes belong to the PHASE 08
 * custom Blade admin, which must reuse these rules. authorize() already
 * restricts to admins so the request is safe to wire up as-is; staff may
 * view collections in admin but not create/edit them (price-adjacent
 * catalogue structure, mirroring SaveraAdminPolicy::changePrices).
 */
class CollectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && method_exists($user, 'isAdmin') && $user->isAdmin();
    }

    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';
        // Route-model binding may pass a Collection or a slug/id; accept both.
        $ignore = $this->route('collection');
        $ignoreId = is_object($ignore) ? $ignore->id : (is_numeric($ignore) ? (int) $ignore : null);

        return [
            'slug' => [
                $required, 'string', 'max:160',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::unique('collections', 'slug')->ignore($ignoreId),
            ],
            'name_ar' => [$required, 'string', 'max:190'],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:190'],
            'description_ar' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'description_en' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'image_url' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'status' => ['sometimes', Rule::in(['active', 'disabled', 'draft'])],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'product_ids' => ['sometimes', 'array', 'max:500'],
            'product_ids.*' => ['integer', 'exists:products,id'],
        ];
    }
}
