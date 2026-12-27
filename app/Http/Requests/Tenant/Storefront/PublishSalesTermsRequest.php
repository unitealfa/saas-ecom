<?php

namespace App\Http\Requests\Tenant\Storefront;

use App\Models\Tenant\Users\User;
use App\Services\Tenant\Authorization\TenantAccess;
use Illuminate\Foundation\Http\FormRequest;

final class PublishSalesTermsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user('tenant');

        return $actor instanceof User && TenantAccess::allows($actor, 'shop.storefront.publish');
    }

    public function rules(): array
    {
        return ['expected_version' => ['required', 'integer', 'min:1'], 'action' => ['required', 'in:publish,unpublish']];
    }
}
