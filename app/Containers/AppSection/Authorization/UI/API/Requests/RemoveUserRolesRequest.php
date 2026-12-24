<?php

namespace App\Containers\AppSection\Authorization\UI\API\Requests;

use App\Containers\AppSection\Authorization\Supports\AccessLevel;
use App\Containers\AppSection\User\Models\User;
use App\Ship\Parents\Requests\Request as ParentRequest;

final class RemoveUserRolesRequest extends ParentRequest
{
    protected array $decode = [
        'user_id',
        'role_ids.*',
    ];
    
    public function rules(): array
    {
        return [
            'user_id' => 'exists:users,id',
            'role_ids' => 'array|required',
            'role_ids.*' => 'required|exists:roles,id',
        ];
    }

    public function authorize(): bool
    {
        $actor = $this->authenticatedUser();
        $target = User::query()->find($this->user_id);

        // An unknown user is reported by the validation rules.
        return $actor->can('users.edit')
            && ($target === null || AccessLevel::canChangeRoles($actor, $target, array_map(intval(...), (array) $this->role_ids)));
    }
}
