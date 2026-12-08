<?php

namespace App\Http\Requests\Tenant\Catalog;

use App\Models\Tenant\Catalog\Tag;
use Illuminate\Support\Facades\Gate;

final class UpdateTagRequest extends StoreTagRequest
{
    public function authorize(): bool
    {
        return Gate::forUser($this->user('tenant'))->allows('update', Tag::class);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [...parent::rules(), 'expected_state' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'is_active' => ['required', 'boolean']];
    }
}
