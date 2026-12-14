<?php

namespace App\Http\Requests\Storefront;

use Illuminate\Foundation\Http\FormRequest;

final class StoreProductReviewRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['display_name' => ['required', 'string', 'max:255'], 'note' => ['required', 'integer', 'between:1,5'],
            'comment' => ['required', 'string', 'max:8000']];
    }
}
