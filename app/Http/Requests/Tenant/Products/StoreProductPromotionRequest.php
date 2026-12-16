<?php

namespace App\Http\Requests\Tenant\Products;

use App\Models\Tenant\Products\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class StoreProductPromotionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::forUser($this->user('tenant'))->allows('promotions', Product::class);
    }

    public function rules(): array
    {
        return ['name' => ['required', 'string', 'max:255'], 'variant_uuid' => ['nullable', 'uuid'],
            'discount_type' => ['required', 'integer', 'in:1,2,3'], 'value' => ['required', 'numeric', 'min:0', 'max:999999999999.99', 'decimal:0,2'],
            'minimum_quantity' => ['required', 'integer', 'min:1', 'max:2147483647'], 'priority' => ['required', 'integer', 'min:-2147483648', 'max:2147483647'],
            'started_at' => ['nullable', 'date_format:Y-m-d\TH:i'], 'ended_at' => ['nullable', 'date_format:Y-m-d\TH:i', ...($this->filled('started_at') ? ['after:started_at'] : [])]];
    }
}
