<?php

namespace App\Http\Requests\Tenant\Storefront;

use App\Models\Tenant\Users\User;
use App\Services\Tenant\Authorization\TenantAccess;
use Illuminate\Foundation\Http\FormRequest;

final class SaveSalesTermsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user('tenant');

        return $actor instanceof User && TenantAccess::allows($actor, 'shop.storefront.content.update');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'expected_version' => ['nullable', 'integer', 'min:1'],
            'text' => ['required', 'string', 'min:1', 'max:50000'],
        ];
    }
}
