<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\FragranceFamily;
use App\Enums\Intensity;
use App\Enums\Occasion;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Admin-ready validation for the three finder fields (Scent Worlds +
 * Finder v1, section 6). Mirrors CollectionRequest: no public write
 * route is registered in this slice — the owner sets these fields in
 * the Filament product form today, and the PHASE 08 Blade admin must
 * reuse these rules if it grows its own product form. authorize()
 * already restricts to admins so the request is safe to wire as-is;
 * guests and customers can never write finder fields.
 *
 * All three fields are internal pending data for v1 (fragrance_family
 * Brand seq 906; intensity and occasion_tags by the same rule, Brand
 * seq 916): these admin-only rules let values be recorded/reviewed
 * internally; they do not publish the fields, filter on them, or make
 * them product claims. The public search request has no such rules
 * at all — stale public parameters are ignored and named in
 * meta.ignored_params.
 *
 * Every field is nullable: sending null (or an empty occasion list,
 * normalized by the admin form) clears the field back to "not recorded
 * yet" instead of forcing a guessed value. Unknown enum values are a
 * 422 validation error, never silently stored or dropped.
 */
class ProductFinderFieldsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && method_exists($user, 'isAdmin') && $user->isAdmin();
    }

    public function rules(): array
    {
        return [
            'fragrance_family' => [
                'sometimes', 'nullable', Rule::in(FragranceFamily::values()),
            ],
            'intensity' => [
                'sometimes', 'nullable', Rule::in(Intensity::values()),
            ],
            'occasion_tags' => ['sometimes', 'nullable', 'array', 'max:4'],
            'occasion_tags.*' => ['string', 'distinct', Rule::in(Occasion::values())],
        ];
    }
}
