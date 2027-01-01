<?php

namespace App\Http\Requests\Api\V1;

use App\Models\World;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Admin-ready world validation (Brand seq 901). No public write route is
 * registered in this slice — world writes belong to the admin (Filament
 * WorldResource today), which must reuse these rules if a write endpoint
 * is ever added. authorize() already restricts to admins so the request
 * is safe to wire up as-is; worlds are editorial publishing, mirroring
 * SaveraAdminPolicy::manageJournal / manageWorlds (admin-only).
 *
 * Publishing through this request is gated the same way the model gates
 * it: status=published requires both titles (EN and AR), a documented
 * hero image (url + source + licence) with alt text in both
 * languages — after merging the payload over the existing record on
 * update — and, when a product list is supplied, a non-empty one. The
 * model hook
 * remains the final enforcement for every writer; this request exists so
 * an admin endpoint fails with field errors instead of a domain refusal.
 *
 * Curated order: `products` is a list of {product_id, sort_order} pairs
 * (manual curation). A future writer syncs world_product from it exactly
 * as given — order is never derived from fragrance_family or any other
 * product field.
 */
class WorldRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && method_exists($user, 'isAdmin') && $user->isAdmin();
    }

    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';
        // Route-model binding may pass a World or a slug/id; accept both.
        $ignore = $this->route('world');
        $ignoreId = is_object($ignore) ? $ignore->id : (is_numeric($ignore) ? (int) $ignore : null);

        return [
            'slug' => [
                $required, 'string', 'max:160',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                // Unique among ACTIVE worlds only: a soft-deleted
                // world's slug may be reused (DB-enforced by the
                // unique index on generated slug_active; this rule is
                // the friendly pre-check, the constraint is final).
                Rule::unique('worlds', 'slug')
                    ->whereNull('deleted_at')
                    ->ignore($ignoreId),
            ],
            'title_ar' => [$required, 'string', 'max:190'],
            'title_en' => ['sometimes', 'nullable', 'string', 'max:190'],
            'description_ar' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'description_en' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'hero_image_url' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'hero_image_source' => ['sometimes', 'nullable', 'string', 'max:500'],
            'hero_image_licence' => ['sometimes', 'nullable', 'string', 'max:500'],
            // Max 200 chars per language (seq 921), matching the
            // Filament admin; column storage stays 500.
            'hero_image_alt_ar' => ['sometimes', 'nullable', 'string', 'max:200'],
            'hero_image_alt_en' => ['sometimes', 'nullable', 'string', 'max:200'],
            'status' => ['sometimes', Rule::in(World::STATUSES)],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'products' => ['sometimes', 'array', 'max:500'],
            'products.*.product_id' => ['required', 'integer', 'exists:products,id', 'distinct'],
            'products.*.sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($this->input('status') !== 'published') {
                return;
            }

            // Merge payload over the existing record so a partial update
            // that only flips status is judged on the resulting record,
            // not on the fields it happened to resend.
            $existing = $this->route('world');
            $existing = is_object($existing) ? $existing : null;
            $merged = fn (string $field) => $this->exists($field)
                ? $this->input($field)
                : $existing?->{$field};

            if (! World::titlesComplete($merged('title_ar'), $merged('title_en'))) {
                $validator->errors()->add(
                    'status',
                    'World cannot be published until both titles (Arabic and English) are present.'
                );
            }

            if (! World::heroDocumented(
                $merged('hero_image_url'),
                $merged('hero_image_source'),
                $merged('hero_image_licence'),
            )) {
                $validator->errors()->add(
                    'status',
                    'World cannot be published until the hero image source and licence are documented.'
                );
            }

            if (! World::heroAltComplete(
                $merged('hero_image_alt_ar'),
                $merged('hero_image_alt_en'),
            )) {
                $validator->errors()->add(
                    'status',
                    'World cannot be published until the hero image alt text is present in both languages.'
                );
            }

            // An explicitly supplied empty product list can never
            // publish. When no list is supplied, the model's gate
            // counts the products already curated on the record.
            if ($this->exists('products') && $this->input('products') === []) {
                $validator->errors()->add(
                    'products',
                    'World cannot be published with no products.'
                );
            }
        });
    }
}
