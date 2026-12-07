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

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D'],
            'category_uuid' => ['required', 'uuid'],
            'description' => ['nullable', 'string', 'max:8000'],
            'allows_customization' => ['sometimes', 'boolean'],
            'customization_instructions' => ['sometimes', 'nullable', 'string', 'max:8000'],
            'sale_unit' => ['required', 'string', 'max:255'],
            'sku' => ['required', 'string', 'max:255'],
            'sale_price' => ['required', 'numeric', 'min:0', 'max:999999999999.99', 'decimal:0,2'],
            'unit_cost' => ['required', 'numeric', 'min:0', 'max:999999999999.99', 'decimal:0,2'],
        ];
    }
}
