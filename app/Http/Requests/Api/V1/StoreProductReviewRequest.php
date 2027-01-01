<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Public review submission validation (commerce slice). Guests and
 * customers may submit; every review lands in moderation regardless.
 * verified_purchase / status / order linkage are NEVER accepted from
 * the client — order_public_id + X-Order-Phone are evidence inputs the
 * service verifies, not assertions it trusts. Guests must leave an
 * email (moderation contact + duplicate guard); it is never published.
 */
class StoreProductReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // public, throttled at the route, moderated always
    }

    public function rules(): array
    {
        $isGuest = $this->user() === null;

        return [
            'author_name' => ['required', 'string', 'max:190'],
            'author_email' => [$isGuest ? 'required' : 'sometimes', 'nullable', 'email', 'max:190'],
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'locale' => ['sometimes', Rule::in(['ar', 'en'])],
            'title' => ['sometimes', 'nullable', 'string', 'max:190'],
            'body' => ['required', 'string', 'min:3', 'max:2000'],
            'order_public_id' => ['sometimes', 'nullable', 'string', 'max:64'],
        ];
    }
}
