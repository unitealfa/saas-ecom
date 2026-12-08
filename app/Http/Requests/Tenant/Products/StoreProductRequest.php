<?php

namespace App\Http\Requests\Tenant\Products;

use App\Models\Tenant\Products\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class StoreProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::forUser($this->user('tenant'))->allows('create', Product::class);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D'],
            'category_uuid' => ['required', 'uuid'],
            'description' => ['nullable', 'string', 'max:8000'],
            'brand' => ['nullable', 'string', 'max:255'],
            'short_description' => ['nullable', 'string', 'max:8000'],
            'images' => ['sometimes', 'array', 'list', 'max:20'],
            'images.*' => ['required', 'file', 'image', 'mimetypes:image/png,image/jpeg,image/webp', 'max:5120', 'dimensions:max_width=5000,max_height=5000'],
            'image_alt' => ['sometimes', 'array', 'list', 'max:20'],
            'image_alt.*' => ['nullable', 'string', 'max:2000'],
            'primary_image' => ['nullable', 'integer', 'min:0', 'max:19'],
            'publish' => ['sometimes', 'boolean'],
            'allows_customization' => ['sometimes', 'boolean'],
            'customization_instructions' => ['sometimes', 'nullable', 'string', 'max:8000'],
            'sale_unit' => ['required', 'string', 'max:255'],
            'sku' => ['required', 'string', 'max:255'],
            'sale_price' => ['required', 'numeric', 'min:0', 'max:999999999999.99', 'decimal:0,2'],
            'unit_cost' => ['required', 'numeric', 'min:0', 'max:999999999999.99', 'decimal:0,2'],
        ];
    }
}
