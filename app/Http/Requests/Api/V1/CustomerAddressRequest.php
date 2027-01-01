<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Shared address rules. Store requires the full address; update (PATCH)
 * accepts any subset. user_id is never accepted from the client — the
 * owner is always the session user (mass-assignment guard).
 */
class CustomerAddressRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'label' => ['sometimes', 'nullable', 'string', 'max:60'],
            'recipient_name' => [$required, 'string', 'max:190'],
            // Loose shape only; canonicalisation is PhoneNormalizer's job
            // at checkout. Egypt-first numbers, optional + and spaces.
            'phone' => [$required, 'string', 'max:30', 'regex:/^[+0-9][0-9\s\-]{6,29}$/'],
            'governorate' => [$required, 'string', 'max:120'],
            'city' => ['sometimes', 'nullable', 'string', 'max:120'],
            'address_text' => [$required, 'string', 'max:1000'],
            'landmark' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_default' => ['sometimes', 'boolean'],
        ];
    }
}
