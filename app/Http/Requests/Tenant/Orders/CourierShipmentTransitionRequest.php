<?php

namespace App\Http\Requests\Tenant\Orders;

use Illuminate\Foundation\Http\FormRequest;

final class CourierShipmentTransitionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user('tenant') !== null;
    }

    public function rules(): array
    {
        return [
            'expected_state' => ['required', 'string', 'size:64'],
            'action' => ['required', 'in:accept,start,delivered,failed,decline'],
            'reason' => ['required_if:action,failed,decline', 'nullable', 'in:Client absent,Client injoignable,Adresse incorrecte,Client refuse le colis,Client demande un autre jour,Autre'],
            'reason_details' => ['required_if:reason,Autre', 'nullable', 'string', 'max:1900'],
        ];
    }
}
