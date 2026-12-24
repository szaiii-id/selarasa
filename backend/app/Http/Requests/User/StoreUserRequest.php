<?php

declare(strict_types=1);

namespace App\Http\Requests\User;

use App\Enums\Role;
use App\Models\User;
use App\Trait\User\UserRequestTrait;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class StoreUserRequest extends FormRequest
{
    use UserRequestTrait;

    public function authorize(): bool
    {
        return $this->user()?->can('create', User::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'max:255', Rule::unique('users', 'username')],
            'password' => ['required', 'string', Password::min(8)->letters()->numbers()],
            'pin_code' => ['nullable', 'string', 'size:6', 'regex:/^[0-9]+$/'],
            'role' => ['required', Rule::enum(Role::class)],
            'is_active' => ['nullable', 'boolean'],
            'outlet_ids' => ['prohibited'],
        ];
    }

    /**
     * Add after validation hooks.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $currentUser = $this->user();

            if ($this->input('role') === Role::Admin->value && $currentUser->role !== Role::Admin) {
                $validator->errors()->add(
                    'role',
                    'Only administrators can create users with the admin role.'
                );
            }
        });
    }
}
