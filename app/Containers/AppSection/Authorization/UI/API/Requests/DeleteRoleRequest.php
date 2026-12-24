<?php

namespace App\Containers\AppSection\Authorization\UI\API\Requests;

use App\Containers\AppSection\Authorization\Models\Role;
use App\Containers\AppSection\Authorization\Supports\AccessLevel;
use App\Ship\Parents\Requests\Request as ParentRequest;

final class DeleteRoleRequest extends ParentRequest
{
    protected array $decode = [
        'role_id',
    ];
    
    public function rules(): array
    {
        return [];
    }

    public function authorize(): bool
    {
        $actor = $this->authenticatedUser();
        $role = Role::query()->find($this->role_id);

        // An unknown role is reported later on.
        return $actor->can('roles.destroy')
            && ($role === null || AccessLevel::canManageRole($actor, $role));
    }
}
