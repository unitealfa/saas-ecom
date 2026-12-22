<?php

namespace App\Http\Requests\Tenant\Storefront;

use App\Models\Tenant\Users\User;
use App\Services\Tenant\Authorization\TenantAccess;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateLandingPageRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user('tenant');

        return $actor instanceof User && TenantAccess::allows($actor, 'shop.storefront.content.update');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'expected_version' => ['required', 'integer', 'min:1'], 'slug' => ['required', 'string', 'max:255', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D'],
            'title' => ['required', 'string', 'max:255'], 'meta_title' => ['nullable', 'string', 'max:255'],
            'meta_description' => ['nullable', 'string', 'max:1000'], 'indexable' => ['sometimes', 'boolean'],
            'content' => ['required', 'array:template,html,css,form_html,form_css'], 'content.template' => ['required', 'string', 'max:40'],
            'content.html' => ['required', 'string', 'max:100000'], 'content.css' => ['nullable', 'string', 'max:30000'],
            'content.form_html' => ['nullable', 'string', 'max:100000'], 'content.form_css' => ['nullable', 'string', 'max:30000'],
        ];
    }
}
