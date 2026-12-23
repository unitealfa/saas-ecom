<?php

namespace App\Http\Requests\Tenant\Products;

use App\Models\Tenant\Products\Product;
use App\Services\Tenant\Products\ProductOptions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class StoreProductOptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::forUser($this->user('tenant'))->allows('options', Product::class);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return $this->isMethod('PUT') ? ProductOptions::updateRules() : ProductOptions::rules();
    }
}
