<?php

namespace App\Http\Requests\Tenant\Shipping;

use App\Models\Tenant\Shipping\CustomerShippingRate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class SaveShopCarrierSelectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::forUser($this->user('tenant'))->allows('update', CustomerShippingRate::class);
    }

    public function rules(): array
    {
        return ['carriers' => ['sometimes', 'array'], 'carriers.*' => ['required', 'uuid', 'distinct']];
    }
}
