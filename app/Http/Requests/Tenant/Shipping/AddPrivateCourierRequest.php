<?php

namespace App\Http\Requests\Tenant\Shipping;

use App\Models\Tenant\Shipping\ShippingProvider;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class AddPrivateCourierRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::forUser($this->user('tenant'))->allows('manage', ShippingProvider::class);
    }

    public function rules(): array
    {
        return ['user_uuid' => ['required', 'uuid']];
    }
}
