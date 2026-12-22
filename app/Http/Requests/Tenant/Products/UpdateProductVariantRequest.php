<?php

namespace App\Http\Requests\Tenant\Products;

use App\Models\Tenant\Products\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class UpdateProductVariantRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::forUser($this->user('tenant'))->allows('variants', Product::class);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'expected_state' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'sku' => ['sometimes', 'required', 'string', 'max:255'],
            'sale_price' => ['required', 'numeric', 'min:0', 'max:999999999999.99', 'decimal:0,2'],
            'unit_cost' => ['required', 'numeric', 'min:0', 'max:999999999999.99', 'decimal:0,2'],
            'is_active' => ['required', 'boolean'],
        ];
    }
}
