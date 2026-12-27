<?php

namespace App\Http\Requests\Tenant\Shipping;

use App\Models\Tenant\Shipping\CustomerShippingRate;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class SaveCustomerShippingRateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::forUser($this->user('tenant'))->allows('update', CustomerShippingRate::class);
    }

    public function rules(): array
    {
        return ['province_uuid' => ['required', 'uuid'], 'municipality_uuid' => ['nullable', 'uuid'],
            'amount' => ['required', 'string', 'regex:/^\d{1,12}(?:\.\d{1,2})?$/D'],
            'expected_amount' => ['nullable', 'string', 'regex:/^\d{1,12}(?:\.\d{1,2})?$/D'],
            'expected_uuid' => ['nullable', 'uuid'],
            'action' => ['nullable', 'in:save,remove']];
    }
}
