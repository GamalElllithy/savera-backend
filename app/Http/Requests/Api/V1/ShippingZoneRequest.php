<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Admin-ready shipping zone validation (commerce slice). Zones/rates
 * are money configuration: admin-only authorize(), no public write
 * route. Governorate names are recorded by operations — validation
 * caps shape, it does not invent or canonicalise place names.
 */
class ShippingZoneRequest extends FormRequest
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
            'name_ar' => [$required, 'string', 'max:190'],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:190'],
            'governorates' => ['sometimes', 'nullable', 'array', 'max:64'],
            'governorates.*' => ['string', 'max:120', 'distinct'],
            'status' => ['sometimes', Rule::in(['active', 'disabled', 'draft'])],
        ];
    }
}
