<?php

namespace App\Containers\AppSection\User\UI\API\Requests;

use App\Containers\AppSection\Authorization\Enums\Role as RoleEnum;
use App\Containers\AppSection\Authorization\Supports\AccessLevel;
use App\Containers\AppSection\User\Enums\Gender;
use App\Containers\AppSection\User\Enums\UserStatus;
use App\Containers\AppSection\User\Models\User;
use App\Ship\Parents\Requests\Request as ParentRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

final class UpdateUserRequest extends ParentRequest
{
    protected array $decode = [
        'user_id',
        'role_ids.*',
    ];

    public function rules(): array
    {
        $isAdmin = $this->user()?->hasRole(RoleEnum::SUPER_ADMIN);
        // Mirrors the gate in UpdateUserController, so the account management
        // fields are validated for exactly the people allowed to send them.
        $canManageUsers = $this->user()?->can('users.edit') ?? false;

        return [
            'name' => 'min:2|max:50',
            'username' => ['nullable', 'string', 'max:50', 'regex:/^[a-z0-9._-]+$/i', Rule::unique('users', 'username')->ignore($this->user_id)],
            'gender' => [Rule::enum(Gender::class), 'nullable'],
            'birth' => ['date', 'nullable'],
            'phone' => ['string', 'max:20', 'nullable'],
            'description' => ['string', 'max:500', 'nullable'],
            'status' => [
                Rule::excludeIf(!$canManageUsers),
                Rule::enum(UserStatus::class),
            ],
            'current_password' => [
                Rule::requiredIf(fn (): bool => !$isAdmin && !is_null($this->user()?->password) && $this->filled('new_password')),
                'current_password:api',
            ],
            'new_password' => [
                Password::default(),
                'required_with:current_password',
            ],
            'new_password_confirmation' => 'required_with:new_password|same:new_password',
            'role_ids' => [Rule::excludeIf(!$canManageUsers), 'sometimes', 'array'],
            'role_ids.*' => ['required', 'exists:roles,id'],
        ];
    }

    public function authorize(): bool
    {
        $actor = $this->authenticatedUser();

        if (!$actor->can('update', [User::class, $this->user_id])) {
            return false;
        }

        // Without users.edit the role list is ignored, see UpdateUserController.
        if (!$this->has('role_ids') || !$actor->can('users.edit')) {
            return true;
        }

        $target = User::query()->find($this->user_id);

        return $target === null
            || AccessLevel::canSyncRoles($actor, $target, array_map(intval(...), (array) $this->role_ids));
    }
}
