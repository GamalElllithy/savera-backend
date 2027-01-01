<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Admin-ready journal category validation (commerce slice). Same
 * contract as JournalArticleRequest: admin-only authorize(), no public
 * write route, reused by the admin UI.
 */
class JournalCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && method_exists($user, 'isAdmin') && $user->isAdmin();
    }

    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';
        $ignore = $this->route('category');
        $ignoreId = is_object($ignore) ? $ignore->id : (is_numeric($ignore) ? (int) $ignore : null);

        return [
            'slug' => [
                $required, 'string', 'max:160',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::unique('journal_categories', 'slug')->ignore($ignoreId),
            ],
            'name_ar' => [$required, 'string', 'max:190'],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:190'],
            'description_ar' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'description_en' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'status' => ['sometimes', Rule::in(['active', 'disabled', 'draft'])],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
        ];
    }
}
