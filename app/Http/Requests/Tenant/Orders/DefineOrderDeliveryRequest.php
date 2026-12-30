<?php

namespace App\Http\Requests\Tenant\Orders;

use App\Models\Tenant\Orders\Order;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class DefineOrderDeliveryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::forUser($this->user('tenant'))->allows('confirm', Order::class);
    }

    public function rules(): array
    {
        return [
            'expected_version' => ['required', 'integer', 'min:0'],
            'revision_uuid' => ['required', 'uuid'],
            'delivery_mode' => ['required', 'integer', 'in:1,2'],
            'delivery_source' => ['nullable', 'in:carrier,shop,private_courier'],
            'carrier_uuid' => ['nullable', 'required_if:delivery_source,carrier', 'uuid'],
            'private_courier_uuid' => ['nullable', 'required_if:delivery_source,private_courier', 'uuid'],
            'address' => ['required_if:delivery_mode,1', 'nullable', 'string', 'max:1000'],
            'pickup_point_uuid' => ['required_if:delivery_mode,2', 'nullable', 'uuid'],
            'customer_shipping_fee' => ['nullable', 'required_if:delivery_source,private_courier', 'numeric', 'min:0', 'max:999999.99', 'decimal:0,2'],
        ];
    }
}
