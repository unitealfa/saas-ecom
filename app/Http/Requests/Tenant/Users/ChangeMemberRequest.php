<?php

namespace App\Http\Requests\Tenant\Users;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class ChangeMemberRequest extends FormRequest
{
    /** @return array{action: string, expected_state: string, last_name?: string|null, first_name?: string|null} */
    public function memberData(): array
    {
        $validated = $this->validated();

        $data = [
            'action' => $validated['action'],
            'expected_state' => $validated['expected_state'],
        ];

        if (array_key_exists('last_name', $validated)) {
            $data['last_name'] = $validated['last_name'];
        }

        if (array_key_exists('first_name', $validated)) {
            $data['first_name'] = $validated['first_name'];
        }

        return $data;
    }

    public function authorize(): bool
    {
        return Gate::forUser($this->user('tenant'))->allows('manageMembership', $this->route('member'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'action' => ['required', 'in:update,suspend,archive'],
            'last_name' => ['required_if:action,update', 'nullable', 'string', 'max:150'],
            'first_name' => ['nullable', 'string', 'max:150'],
            'expected_state' => ['required', 'string', 'size:64'],
        ];
    }
}
