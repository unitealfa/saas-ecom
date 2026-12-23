<?php

namespace App\Http\Requests\Tenant\Storefront;

use App\Models\Tenant\Users\User;
use App\Services\Tenant\Authorization\TenantAccess;
use Illuminate\Foundation\Http\FormRequest;

final class ManageLandingPageUrlRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user('tenant');

        return $actor instanceof User && TenantAccess::allows($actor, 'shop.storefront.content.update');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['expected_version' => ['required', 'integer', 'min:1'], 'slug' => ['required', 'string', 'max:255', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D']];
    }
}
