<?php

namespace App\Http\Requests\Tenant\Shipping;

use App\Models\Tenant\Shipping\ShippingProvider;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class UpdatePrivateCourierRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::forUser($this->user('tenant'))->allows('manage', ShippingProvider::class);
    }

    public function rules(): array
    {
        return [
            'action' => ['required', 'string', 'in:toggle,remove'],
            'expected_state' => ['required', 'string', 'size:64'],
            'is_active' => ['required_if:action,toggle', 'boolean'],
        ];
    }
}
