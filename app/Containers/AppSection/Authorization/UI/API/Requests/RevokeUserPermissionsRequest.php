<?php

namespace App\Containers\AppSection\Authorization\UI\API\Requests;

use App\Containers\AppSection\Authorization\Supports\AccessLevel;
use App\Containers\AppSection\User\Models\User;
use App\Ship\Parents\Requests\Request as ParentRequest;

final class RevokeUserPermissionsRequest extends ParentRequest
{
    protected array $decode = [
        'user_id',
        'permission_ids.*',
    ];
    
    public function rules(): array
    {
        return [
            'user_id' => 'exists:users,id',
            'permission_ids' => 'array|required',
            'permission_ids.*' => 'exists:permissions,id',
        ];
    }

    public function authorize(): bool
    {
        $actor = $this->authenticatedUser();
        $target = User::query()->find($this->user_id);

        // An unknown user is reported by the validation rules.
        return $actor->can('users.edit')
            && ($target === null || AccessLevel::canChangePermissions($actor, $target, array_map(intval(...), (array) $this->permission_ids)));
    }
}
