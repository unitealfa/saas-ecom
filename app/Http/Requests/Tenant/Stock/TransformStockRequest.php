<?php

namespace App\Http\Requests\Tenant\Stock;

use App\Models\Tenant\Products\ProductVariant;
use App\Services\Tenant\Stock\StockTransformation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class TransformStockRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::forUser($this->user('tenant'))->allows('transform', ProductVariant::class);
    }

    public function rules(): array
    {
        return StockTransformation::rules();
    }
}
