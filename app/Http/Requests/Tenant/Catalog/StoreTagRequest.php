<?php

namespace App\Http\Requests\Tenant\Catalog;

use App\Models\Tenant\Catalog\Tag;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class StoreTagRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::forUser($this->user('tenant'))->allows('create', Tag::class);
    }

    protected function prepareForValidation(): void
    {
        foreach (['name', 'slug', 'description'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => trim($this->input($field))]);
            }
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D'],
            'description' => ['nullable', 'string', 'max:8000'],
            'parent_uuid' => ['prohibited'],
            'record_type' => ['prohibited'],
        ];
    }
}
