<?php

declare(strict_types=1);

namespace App\Http\Requests\User;

use App\Enums\Role;
use App\Models\User;
use App\Trait\User\UserRequestTrait;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class UpdateUserRequest extends FormRequest
{
    use UserRequestTrait;

    public function authorize(): bool
    {
        $target = User::query()->find($this->route('user'));

        // A missing target deliberately returns true: the service resolves the
        // user later and responds 404, preserving the existing API contract.
        // No action can ever run against a model that does not exist.
        return $target ? ($this->user()?->can('update', $target) ?? false) : true;
    }

    public function rules(): array
    {
        $userId = $this->route('user');

        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'username' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                Rule::unique('users', 'username')->ignore($userId),
            ],
            'password' => ['nullable', 'string', Password::min(8)->letters()->numbers()],
            'pin_code' => ['nullable', 'string', 'size:6', 'regex:/^[0-9]+$/'],
            'role' => ['sometimes', 'required', Rule::enum(Role::class)],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    /**
     * Add after validation hooks.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $currentUser = $this->user();

            // Prevent privilege escalation via update
            if ($this->has('role') && $this->input('role') === Role::Admin->value && $currentUser->role !== Role::Admin) {
                $validator->errors()->add(
                    'role',
                    'Only administrators can assign the admin role.'
                );
            }
        });
    }
}
