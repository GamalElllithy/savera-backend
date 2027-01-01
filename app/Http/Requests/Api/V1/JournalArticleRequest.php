<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Admin-ready journal article validation (commerce slice), mirroring
 * CollectionRequest: no public write route is registered — article
 * writes belong to the admin (Filament resource today, PHASE 08 admin
 * later), which must reuse these rules. authorize() is admin-only, so
 * guests/customers/staff can never write. Publishing requires a body in
 * at least one locale; a future published_at schedules the article.
 */
class JournalArticleRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user !== null && method_exists($user, 'isAdmin') && $user->isAdmin();
    }

    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';
        $ignore = $this->route('article');
        $ignoreId = is_object($ignore) ? $ignore->id : (is_numeric($ignore) ? (int) $ignore : null);

        return [
            'category_id' => ['sometimes', 'nullable', 'integer', 'exists:journal_categories,id'],
            'slug' => [
                $required, 'string', 'max:200',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::unique('journal_articles', 'slug')->ignore($ignoreId),
            ],
            'title_ar' => [$required, 'string', 'max:300'],
            'title_en' => ['sometimes', 'nullable', 'string', 'max:300'],
            'excerpt_ar' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'excerpt_en' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'body_ar' => ['sometimes', 'nullable', 'string', 'max:100000'],
            'body_en' => ['sometimes', 'nullable', 'string', 'max:100000'],
            'cover_image_url' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'status' => ['sometimes', Rule::in(['draft', 'published', 'archived'])],
            'published_at' => ['sometimes', 'nullable', 'date'],
            'seo_title' => ['sometimes', 'nullable', 'string', 'max:300'],
            'seo_description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'featured' => ['sometimes', 'boolean'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($this->input('status') === 'published'
                && trim((string) $this->input('body_ar', '')) === ''
                && trim((string) $this->input('body_en', '')) === '') {
                $validator->errors()->add('body_ar',
                    'المقال المنشور لازم يكون له محتوى بعربي أو إنجليزي على الأقل.');
            }
        });
    }
}
