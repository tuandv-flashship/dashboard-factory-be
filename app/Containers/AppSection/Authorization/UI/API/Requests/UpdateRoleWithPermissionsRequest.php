<?php

namespace App\Containers\AppSection\Authorization\UI\API\Requests;

use App\Containers\AppSection\Authorization\Models\Role;
use App\Containers\AppSection\Authorization\Supports\AccessLevel;
use App\Containers\AppSection\Authorization\Supports\RoleDepartments;
use App\Ship\Parents\Requests\Request as ParentRequest;

final class UpdateRoleWithPermissionsRequest extends ParentRequest
{
    protected array $decode = [
        'role_id',
        'permission_ids.*',
        'permission_scopes.*.permission_id',
        'permission_scopes.*.department_ids.*',
    ];
    
    public function rules(): array
    {
        return [
            'role_id'          => 'exists:roles,id',
            'display_name'     => 'nullable|max:100',
            'description'      => 'nullable|max:255',
            'permission_ids'   => 'sometimes|array',
            'permission_ids.*' => 'required|exists:permissions,id',
            'permission_scopes'                    => 'sometimes|array',
            'permission_scopes.*.permission_id'    => 'required|exists:permissions,id',
            'permission_scopes.*.department_ids'    => 'required|array|min:1',
            'permission_scopes.*.department_ids.*'  => 'required|exists:departments,id',
        ];
    }

    public function authorize(): bool
    {
        $actor = $this->authenticatedUser();
        $role = Role::query()->find($this->role_id);

        if (!$actor->can('roles.edit')) {
            return false;
        }

        // An unknown role is reported by the validation rules.
        if ($role === null || $this->permission_ids === null) {
            return $role === null || AccessLevel::canManageRole($actor, $role);
        }

        return AccessLevel::canSyncRolePermissions($actor, $role, RoleDepartments::inherited(
            array_map(intval(...), (array) $this->permission_ids),
            (array) $this->permission_scopes,
        ));
    }
}
