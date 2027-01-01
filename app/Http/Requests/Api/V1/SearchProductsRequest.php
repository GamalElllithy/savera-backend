<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Product search/filter input. Unknown collection slugs are NOT a
 * validation error: they return an honest empty result set. Prices are
 * filter bounds only — they never set or alter a product price.
 *
 * All three finder fields are RETIRED from public filtering for v1:
 * fragrance_family (Brand seq 906) and, by the same rule, intensity
 * and occasion_tags (Brand seq 916, lily, from Jody review 915). Their
 * values are client-pending and unconfirmed, so none of them is a
 * filter, a navigation/facet option, or a public product fact until
 * values are confirmed from a real source. They deliberately have no
 * rules here (nor do the old parameter names `family` for
 * fragrance_family and `occasion` for occasion_tags), so a stale
 * client sending any of them — matching value, non-matching value,
 * conflicting values, unknown value, or empty — gets exactly the
 * result set it would get without them: never a 422, and the
 * parameters cannot filter, hide, or show any product.
 *
 * Ignoring is visible, not silent: ProductSearchController returns
 * `meta.ignored_params` listing the retired parameter names actually
 * present in the request (only those present, canonical order below;
 * an empty list when none were sent). The columns/enums stay as
 * internal pending data only (see App\Enums\FragranceFamily,
 * App\Enums\Intensity, App\Enums\Occasion).
 */
class SearchProductsRequest extends FormRequest
{
    /**
     * Retired finder parameter names, in canonical report order.
     * `family` and `occasion` are the old public parameter names for
     * the fragrance_family and occasion_tags fields.
     *
     * @var list<string>
     */
    public const RETIRED_PARAMS = [
        'fragrance_family',
        'family',
        'intensity',
        'occasion',
        'occasion_tags',
    ];

    public function authorize(): bool
    {
        return true; // public catalogue search
    }

    /**
     * Retired parameters actually present in this request, in
     * RETIRED_PARAMS order. Presence is key-based: an empty value
     * (?intensity=) still counts as sent. Values are never read,
     * validated, or echoed back.
     *
     * @return list<string>
     */
    public function ignoredRetiredParams(): array
    {
        $input = $this->all();

        return array_values(array_filter(
            self::RETIRED_PARAMS,
            fn (string $param) => array_key_exists($param, $input)
        ));
    }

    public function rules(): array
    {
        return [
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'collection' => ['sometimes', 'nullable', 'string', 'max:160'],
            'availability' => ['sometimes', 'in:all,in_stock,out_of_stock'],
            'min_price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'max_price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'sort' => ['sometimes', 'in:relevance,price_asc,price_desc,newest'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $min = $this->input('min_price');
            $max = $this->input('max_price');
            if ($min !== null && $max !== null && (float) $max < (float) $min) {
                $validator->errors()->add('max_price', 'max_price must be greater than or equal to min_price.');
            }
        });
    }
}
