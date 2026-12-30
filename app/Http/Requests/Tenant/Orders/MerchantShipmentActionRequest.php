<?php

namespace App\Http\Requests\Tenant\Orders;

use App\Models\Tenant\Orders\Order;
use App\Models\Tenant\Users\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class MerchantShipmentActionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user('tenant');
        if (! $actor instanceof User) {
            return false;
        }
        $action = (string) $this->input('action');
        $ability = str_starts_with($action, 'correct_') ? 'correctDelivery' : 'assignDelivery';

        return Gate::forUser($actor)->allows($ability, Order::class);
    }

    public function rules(): array
    {
        return [
            'action' => ['required', 'in:return,returned,retry,reopen,correct_delivered,correct_failed'],
            'expected_state' => ['required', 'string', 'size:64'],
            'expected_version' => ['required', 'integer', 'min:1'],
            'shipment_uuid' => ['required', 'uuid'],
            'courier_uuid' => ['nullable', 'required_if:action,retry', 'uuid'],
            'reason' => ['nullable', 'required_if:action,correct_delivered,correct_failed,reopen', 'string', 'max:2000'],
        ];
    }
}
