<?php

namespace App\Http\Requests\Tenant\Catalog;

use App\Models\Tenant\Catalog\Category;
use Illuminate\Support\Facades\Gate;

final class UpdateCategoryRequest extends StoreCategoryRequest
{
    public function authorize(): bool
    {
        return Gate::forUser($this->user('tenant'))->allows('update', Category::class);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [...parent::rules(),
            'position' => ['required', 'integer', 'min:-2147483648', 'max:2147483647'],
            'is_active' => ['sometimes', 'boolean'],
            'expected_state' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
        ];
    }
}
