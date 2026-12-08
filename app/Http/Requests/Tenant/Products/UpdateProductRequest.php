<?php

namespace App\Http\Requests\Tenant\Products;

use App\Models\Tenant\Products\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class UpdateProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::forUser($this->user('tenant'))->allows('update', Product::class);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D'],
            'category_uuid' => ['required', 'uuid'],
            'description' => ['nullable', 'string', 'max:8000'],
            'allows_customization' => ['sometimes', 'boolean'],
            'customization_instructions' => ['sometimes', 'nullable', 'string', 'max:8000'],
            'short_description' => ['sometimes', 'nullable', 'string', 'max:8000'],
            'brand' => ['sometimes', 'nullable', 'string', 'max:255'],
            'sale_unit' => ['required', 'string', 'max:255'],
            'expected_state' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
        ];
    }
}
