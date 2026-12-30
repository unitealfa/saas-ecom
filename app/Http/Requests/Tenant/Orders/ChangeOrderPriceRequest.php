<?php

namespace App\Http\Requests\Tenant\Orders;

use App\Models\Tenant\Orders\Order;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class ChangeOrderPriceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::forUser($this->user('tenant'))->allows('updatePrice', Order::class);
    }

    public function rules(): array
    {
        return [
            'expected_version' => ['required', 'integer', 'min:1'],
            'revision_uuid' => ['required', 'uuid'],
            'unit_price' => ['required', 'string', 'regex:/^\d{1,6}(?:\.\d{1,2})?$/D'],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }
}
