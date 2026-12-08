<?php

namespace App\Http\Requests\Tenant\Products;

use App\Models\Tenant\Products\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class UpdateProductPublicationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::forUser($this->user('tenant'))->allows('publish', Product::class);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'expected_state' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'action' => ['required', 'in:publish,unpublish'],
        ];
    }
}
