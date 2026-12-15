<?php

namespace App\Http\Requests\Tenant\Stock;

use App\Models\Tenant\Products\ProductVariant;
use App\Services\Tenant\Stock\StockManager;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class StoreStockMovementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::forUser($this->user('tenant'))->allows((string) $this->input('type') === '9' ? 'adjust' : 'record', ProductVariant::class);
    }

    public function rules(): array
    {
        return StockManager::rules();
    }
}
