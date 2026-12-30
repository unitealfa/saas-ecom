<?php

namespace App\Http\Requests\Tenant\Orders;

use App\Models\Tenant\Orders\Order;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class ChangeOrderVariantRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::forUser($this->user('tenant'))->allows('updateVariant', Order::class);
    }

    public function rules(): array
    {
        return [
            'expected_version' => ['required', 'integer', 'min:1'],
            'revision_uuid' => ['required', 'uuid'],
            'variant_uuid' => ['required', 'uuid'],
        ];
    }
}
