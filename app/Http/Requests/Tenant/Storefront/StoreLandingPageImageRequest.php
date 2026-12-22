<?php

namespace App\Http\Requests\Tenant\Storefront;

use App\Models\Tenant\Users\User;
use App\Services\Tenant\Authorization\TenantAccess;
use Illuminate\Foundation\Http\FormRequest;

final class StoreLandingPageImageRequest extends FormRequest
{
    public function authorize(): bool
    {
        $actor = $this->user('tenant');

        return $actor instanceof User && TenantAccess::allows($actor, 'shop.storefront.media.update');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $file = ['file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'];

        return [
            'image' => ['required_without:images', 'prohibits:images', ...$file],
            'images' => ['required_without:image', 'prohibits:image', 'array', 'list', 'min:1', 'max:10'],
            'images.*' => ['required', ...$file],
        ];
    }
}
