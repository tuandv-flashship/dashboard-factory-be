<?php

namespace App\Containers\AppSection\Authorization\UI\API\Requests;

use App\Containers\AppSection\Authorization\Models\Role;
use App\Containers\AppSection\Authorization\Supports\AccessLevel;
use App\Ship\Parents\Requests\Request as ParentRequest;

final class SyncRolePermissionsRequest extends ParentRequest
{
    protected array $decode = [
        'role_id',
        'permission_ids.*',
    ];
    
    public function rules(): array
    {
        return [
            'role_id' => 'exists:roles,id',
            'permission_ids' => 'array|required',
            'permission_ids.*' => 'required|exists:permissions,id',
        ];
    }

    public function authorize(): bool
    {
        $actor = $this->authenticatedUser();
        $role = Role::query()->find($this->role_id);

        // An unknown role is reported later on.
        return $actor->can('roles.edit')
            && ($role === null || AccessLevel::canSyncRolePermissions($actor, $role, array_fill_keys(array_map(intval(...), (array) $this->permission_ids), null)));
    }
}
