<?php

namespace App\Http\Requests\Central\Subscriptions;

use App\Models\Central\Subscriptions\Subscription;
use Illuminate\Foundation\Http\FormRequest;

final class QuotaChoiceRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->has('encoded_choices')) {
            $encoded = $this->input('encoded_choices');
            // One POST field supports catalogs larger than PHP's max_input_vars.
            $this->merge(['choices' => is_string($encoded) ? json_decode($encoded, true) : null]);
        }
    }

    public function authorize(): bool
    {
        return $this->user('central')?->can('purchase', Subscription::class) === true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = ['version' => ['required', 'integer', 'min:1']];
        if ($this->route()?->getActionMethod() === 'save') {
            $rules += [
                'choices' => ['sometimes', 'array'],
                'choices.*' => ['array', 'list'],
                'choices.*.*' => ['required', 'uuid'],
                // Placed last in the HTML form so a truncated POST never discards selections.
                'complete' => ['required', 'accepted'],
            ];
        }

        return $rules;
    }
}
